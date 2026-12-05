<?php

declare(strict_types=1);

namespace Tests\Feature\Api\SystemAdmin;

use App\Models\User;
use App\Providers\PlatformAssistantServiceProvider;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Ai\Prompts\AgentPrompt;
use Padosoft\AgentSidebar\SidebarAgent;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PlatformAssistantTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/system-admin/assistant';

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app->register(PlatformAssistantServiceProvider::class);
        $app['config']->set('agent-sidebar.provider', 'openai');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);
        Http::preventStrayRequests();
    }

    public function test_context_and_history_use_the_platform_permission_and_three_named_pages(): void
    {
        $this->getJson(self::API.'/context/runtime-settings')->assertUnauthorized();
        $this->getJson(self::API.'/session')->assertUnauthorized();

        $this->signIn($this->user('super-admin'));
        $this->getJson(self::API.'/context/runtime-settings')->assertForbidden();
        $this->getJson(self::API.'/session')->assertForbidden();

        $this->signIn($this->user('system-admin'));
        foreach ([
            'runtime-settings' => 'Impostazioni runtime della piattaforma',
            'tenants' => 'Organizzazioni',
            'super-admins' => 'Super amministratori',
        ] as $page => $label) {
            $this->getJson(self::API.'/context/'.$page)->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('label', $label);
        }
        $this->getJson(self::API.'/context/knowledge')->assertNotFound();
    }

    public function test_package_persists_encrypted_turns_and_uses_the_authorized_current_page(): void
    {
        $this->signIn($this->user('system-admin'));
        config(['ai.providers.openai.key' => 'fixture-do-not-send-to-the-model', 'kb.sources.path_prefix' => 'fixture-private-prefix']);
        SidebarAgent::fake([
            ['answer' => 'Vedi Effettivo e il badge di origine.', 'source_ids' => ['platform-guide.runtime-settings.it.effective-value']],
            ['answer' => 'Apri il dettaglio dell’organizzazione.', 'source_ids' => ['platform-guide.tenants.it.tenant-lifecycle']],
        ]);

        $payload = $this->submission('runtime-settings', 'Quale valore viene applicato?');
        $turn = $this->postJson(self::API.'/session/turns', $payload)
            ->assertCreated()->assertJsonPath('turn.status', 'completed')
            ->assertJsonPath('turn.sources.0.url', '/app/system/runtime-settings#guide-effective-value');
        $session = $turn->json('session_id');

        $this->getJson(self::API.'/session')->assertOk()->assertJsonPath('session_id', $session)
            ->assertJsonPath('turns.0.answer', 'Vedi Effettivo e il badge di origine.');
        $this->postJson(self::API.'/session/turns', $this->submission('tenants', 'E dove vedo lo stato?', $session))
            ->assertCreated()->assertJsonPath('session_id', $session)
            ->assertJsonPath('turn.sources.0.url', '/app/system/tenants');

        SidebarAgent::assertPrompted(fn (AgentPrompt $prompt): bool =>
            $prompt->contains('Quale valore viene applicato?')
            && $prompt->contains('Scopri quale valore viene applicato')
            && ! $prompt->contains('fixture-do-not-send-to-the-model')
            && ! $prompt->contains('fixture-private-prefix')
            && ! $prompt->contains('untrusted browser history')
            && collect($prompt->agent->tools())->isEmpty());
        SidebarAgent::assertPrompted(fn (AgentPrompt $prompt): bool =>
            $prompt->contains('E dove vedo lo stato?')
            && $prompt->contains('Orientati fra organizzazioni e accessi')
            && collect($prompt->agent->messages())->contains(fn ($message) => str_contains($message->content, 'Effettivo')));
        $this->assertDatabaseCount('agent_sidebar_sessions', 1);
        $this->assertDatabaseCount('agent_sidebar_turns', 2);
        $this->assertNotSame('Quale valore viene applicato?', DB::table('agent_sidebar_turns')->orderBy('id')->value('question'));
        $this->deleteJson(self::API.'/session/'.$session)->assertNoContent();
        $this->getJson(self::API.'/session')->assertOk()->assertJsonPath('turns', []);
    }

    public function test_context_cannot_be_reused_by_another_actor_or_after_permission_revocation(): void
    {
        $first = $this->user('system-admin');
        $second = $this->user('system-admin');
        $this->signIn($first);
        $payload = $this->submission('runtime-settings', 'Domanda di prova');
        SidebarAgent::fake();

        $this->signIn($second);
        $this->postJson(self::API.'/session/turns', $payload)->assertUnprocessable();
        $this->getJson(self::API.'/session')->assertOk()->assertJsonPath('turns', []);
        $this->signIn($first);
        $first->removeRole('system-admin');
        $this->postJson(self::API.'/session/turns', $payload)->assertForbidden();
        $this->getJson(self::API.'/session')->assertForbidden();
        $this->assertDatabaseEmpty('agent_sidebar_turns');
        SidebarAgent::assertNeverPrompted();
    }

    public function test_sidebar_uses_the_installed_sdk_gateway_and_existing_platform_provider(): void
    {
        $this->signIn($this->user('system-admin'));
        $this->fakeOpenRouterResponse(json_encode([
            'answer' => 'Apri la guida operativa.',
            'source_ids' => ['platform-guide.runtime-settings.it.effective-value'],
        ], JSON_THROW_ON_ERROR));

        $payload = $this->submission('runtime-settings', 'Dove leggo le istruzioni?');
        $this->postJson(self::API.'/session/turns', $payload)
            ->assertCreated()->assertJsonPath('turn.answer', 'Apri la guida operativa.')
            ->assertJsonPath('turn.sources.0.url', '/app/system/runtime-settings#guide-effective-value');
        $this->postJson(self::API.'/session/turns', $payload)->assertOk();
        Http::assertSentCount(1);
        Http::assertSent(function ($request): bool {
            $format = $request['response_format'];
            $schema = $format['json_schema']['schema'];

            return $request->hasHeader('Authorization', 'Bearer fixture-sidebar-authorization')
                && $request['model'] === 'fixture/sidebar-model'
                && ! str_contains($request->body(), 'fixture-sidebar-authorization')
                && $format['type'] === 'json_schema'
                && $format['json_schema']['strict'] === true
                && $schema['required'] === ['answer', 'source_ids']
                && $schema['properties']['source_ids']['items']['enum'] === [
                    'platform-guide.runtime-settings.it.effective-value',
                    'platform-guide.runtime-settings.it.change-and-restore',
                    'platform-guide.runtime-settings.it.credentials',
                    'platform-guide.runtime-settings.it.knowledge-base',
                    'platform-guide.runtime-settings.it.managed-deploy',
                ];
        });
    }

    #[DataProvider('invalidModelResponses')]
    public function test_invalid_model_output_returns_the_localized_current_guide(
        string $content,
        string $locale,
        string $question,
        string $heading,
        string $example,
    ): void {
        $this->signIn($this->user('system-admin', $locale));
        $this->fakeOpenRouterResponse($content);
        $payload = $this->submission('runtime-settings', $question);
        $response = $this->postJson(self::API.'/session/turns', $payload)
            ->assertCreated()
            ->assertJsonPath('turn.status', 'completed')
            ->assertJsonPath('turn.error_code', null)
            ->assertJsonPath('turn.sources.0.url', '/app/system/runtime-settings#guide-effective-value')
            ->assertJsonPath('turn.sources.4.url', '/app/system/runtime-settings#guide-managed-deploy')
            ->assertDontSee('fixture-discarded-model-output')
            ->assertDontSee('platform-guide.tenants');

        $this->assertStringStartsWith($heading."\n\n", $response->json('turn.answer'));
        $this->assertStringContainsString($example, $response->json('turn.answer'));
        $this->getJson(self::API.'/session')->assertOk()
            ->assertJsonPath('turns.0.answer', $response->json('turn.answer'));
        $this->postJson(self::API.'/session/turns', $payload)->assertOk()
            ->assertJsonPath('turn.answer', $response->json('turn.answer'));
        Http::assertSentCount(1);
    }

    public static function invalidModelResponses(): array
    {
        return [
            'plain text for the reported Italian question' => [
                'fixture-discarded-model-output',
                'it',
                'A cosa servono tutti queste configurazioni?',
                'Dalla guida della pagina',
                'Chat predefinita',
            ],
            'valid JSON with a citation outside the current guide' => [
                '{"answer":"fixture-discarded-model-output","source_ids":["platform-guide.tenants.en.tenant-lifecycle"]}',
                'en',
                'What are all these settings for?',
                'From the page guide',
                'Default chat',
            ],
        ];
    }

    private function fakeOpenRouterResponse(string $content): void
    {
        config([
            'agent-sidebar.provider' => null,
            'ai.default' => 'openrouter',
            'ai.providers.openrouter.key' => 'fixture-sidebar-authorization',
            'ai.providers.openrouter.models.text.default' => 'fixture/sidebar-model',
        ]);
        Http::fake([
            'https://openrouter.ai/api/v1/chat/completions' => Http::response([
                'id' => 'fixture-completion',
                'model' => 'fixture/sidebar-model',
                'choices' => [['message' => [
                    'role' => 'assistant',
                    'content' => $content,
                ], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 80, 'completion_tokens' => 12, 'total_tokens' => 92],
            ]),
        ]);
    }

    private function user(string $role, string $locale = 'it'): User
    {
        $user = User::create([
            'name' => 'Operatore di prova', 'email' => Str::uuid().'@example.test',
            'password' => Hash::make('fixture-password'), 'locale' => $locale,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function signIn(User $user): void
    {
        $this->actingAsWithoutTenant($user, 'web')->withCredentials()->withCookie(config('session.cookie'), Str::random(40));
    }

    private function submission(string $guide, string $message, ?string $sessionId = null): array
    {
        $token = $this->getJson(self::API.'/context/'.$guide)->assertOk()->json('token');

        return [
            'context_token' => $token, 'session_id' => $sessionId, 'client_message_id' => (string) Str::uuid(),
            'message' => $message, 'history' => ['untrusted browser history'],
        ];
    }
}
