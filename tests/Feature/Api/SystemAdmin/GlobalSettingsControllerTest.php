<?php

declare(strict_types=1);

namespace Tests\Feature\Api\SystemAdmin;

use App\Ai\AiManager;
use App\Models\User;
use App\Services\Admin\AppSettingsResolver;
use App\Services\Kb\Chat\ChatRetrievalService;
use App\Services\Kb\KbSearchService;
use App\Services\Kb\Retrieval\SearchResult;
use App\Services\RuntimeSettings\GlobalSettingsResolver;
use App\Services\RuntimeSettings\ManageGlobalSettings;
use App\Support\AppSettings\AppSettingRegistry;
use App\Support\TenantContext;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\AiManager as SdkAiManager;
use Tests\TestCase;

final class GlobalSettingsControllerTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/system-admin/runtime-settings';

    private const SECRET_KEY = 'ai.providers.openai.key';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);
    }

    public function test_direct_routes_enforce_platform_access_and_a_fixed_catalogue(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        foreach (['viewer', 'admin', 'super-admin'] as $role) {
            $this->actingAsWithoutTenant($this->user($role))
                ->getJson(self::URL)->assertForbidden();
            $this->putJson(self::URL.'/ai.default', ['action' => 'set', 'value' => 'openrouter'])
                ->assertForbidden();
        }

        $this->actingAsWithoutTenant($this->user('system-admin'));
        foreach (['app.key', 'database.default', 'ai.provider'] as $key) {
            $this->putJson(self::URL.'/'.$key, ['action' => 'set', 'value' => 'openrouter'])
                ->assertUnprocessable();
        }
        $this->getJson(self::URL)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertFalse(AppSettingRegistry::has(self::SECRET_KEY));
        $this->assertFalse(AppSettingRegistry::has('ai.default'));
    }

    public function test_secret_import_rotation_and_removal_are_audited_without_exposing_values(): void
    {
        $environment = 'synthetic-canary-environment-3Yjv';
        $replacement = 'synthetic-canary-replacement-6bTx';
        config(['ai.providers.openai.key' => $environment, 'ai.runtime_origins' => ['providers.openai.key' => 'env']]);

        $actor = $this->user('system-admin');
        $this->actingAsWithoutTenant($actor)->withHeader('X-Tenant-Id', 'forged-tenant');
        $read = fn () => $this->getJson(self::URL)->assertOk()
            ->assertDontSee($environment)->assertDontSee($replacement)->json('fields')[self::SECRET_KEY];

        $this->assertSame('env', $read()['source']);
        $this->assertTrue($read()['can_import']);
        $this->assertArrayNotHasKey('fallback', $read());
        $this->assertArrayNotHasKey('value', $read());

        $url = self::URL.'/'.self::SECRET_KEY;
        $this->putJson($url, ['action' => 'import'])->assertOk()->assertDontSee($environment);
        $this->putJson($url, ['action' => 'import'])->assertOk();
        $this->assertDatabaseCount('global_runtime_setting_audit', 1);
        $this->assertSame($environment, app(GlobalSettingsResolver::class)->value(self::SECRET_KEY));
        $cipher = DB::table(GlobalSettingsResolver::TABLE)->where('setting_key', self::SECRET_KEY)->value('stored_value');
        $this->assertStringNotContainsString($environment, $cipher);
        $this->assertSame($environment, Crypt::decryptString($cipher));
        $this->assertSame('db', $read()['source']);

        $original = $read()['revision'];
        $this->putJson($url, ['action' => 'set', 'revision' => $original, 'value' => $replacement])
            ->assertOk()->assertDontSee($replacement);
        $this->assertSame($replacement, app(SdkAiManager::class)->getInstanceConfig('openai')['key']);
        $this->putJson($url, ['action' => 'import'])->assertConflict()->assertDontSee($environment);
        $this->putJson($url, ['action' => 'import', 'revision' => $original, 'confirm_overwrite' => true])->assertConflict();
        $this->putJson($url, ['action' => 'import', 'revision' => $read()['revision']])->assertConflict();
        $this->putJson($url, ['action' => 'import', 'revision' => $read()['revision'], 'confirm_overwrite' => true])->assertOk();
        $this->putJson($url, ['action' => 'clear', 'revision' => $read()['revision']])->assertOk();
        $this->assertSame('env', $read()['source']);
        $this->assertSame($environment, app(GlobalSettingsResolver::class)->value(self::SECRET_KEY));
        $this->assertSame(['import', 'set', 'import', 'clear'], DB::table('global_runtime_setting_audit')->orderBy('id')->pluck('action')->all());
        $this->assertDatabaseHas('global_runtime_setting_audit', [
            'actor_id' => $actor->id, 'setting_key' => self::SECRET_KEY, 'action' => 'clear',
        ]);
    }

    public function test_typed_values_and_fallback_provenance_preserve_false_zero_and_empty_string(): void
    {
        config([
            'kb.runtime_origins' => ['embedding_cache.enabled' => 'env', 'default_min_similarity' => 'default'],
            'kb.embedding_cache.enabled' => true,
            'kb.default_min_similarity' => 0.3,
            'ai.providers.openrouter.x_title' => 'AskMyDocs',
            'ai.runtime_origins' => [],
            'ai.providers.regolo.key' => null,
        ]);
        $this->actingAsWithoutTenant($this->user('system-admin'));
        $fields = fn () => $this->getJson(self::URL)->assertOk()->json('fields');
        $this->assertSame('default', $fields()['kb.default_min_similarity']['source']);
        $this->assertSame('unknown', $fields()['ai.providers.openrouter.x_title']['source']);
        $this->assertSame('absent', $fields()['ai.providers.regolo.key']['source']);
        foreach (['kb.embedding_cache.enabled' => false, 'kb.default_min_similarity' => 0, 'ai.providers.openrouter.x_title' => ''] as $key => $value) {
            $this->putJson(self::URL.'/'.$key, ['action' => 'set', 'value' => $value])->assertOk();
            $this->assertSame($value, $fields()[$key]['value']);
            $this->assertSame('db', $fields()[$key]['source']);
        }

        $this->putJson(self::URL.'/kb.default_limit', ['action' => 'set', 'value' => true])->assertUnprocessable();
        $this->putJson(self::URL.'/kb.default_min_similarity', ['action' => 'set', 'value' => 1.5])->assertUnprocessable();
        $this->putJson(self::URL.'/kb.default_min_similarity', ['action' => 'import'])->assertUnprocessable();
        $this->putJson(self::URL.'/kb.embedding_cache.enabled', ['action' => 'clear', 'revision' => $fields()['kb.embedding_cache.enabled']['revision']])->assertOk();
        $this->assertTrue($fields()['kb.embedding_cache.enabled']['value']);
    }

    public function test_worker_scope_picks_up_new_sdk_credentials_and_tenant_override_stays_first(): void
    {
        config(['ai.default' => 'openai', 'ai.embeddings_provider' => null]);
        $tenant = app(TenantContext::class)->current();
        $ai = app(AiManager::class);
        $sdk = app(SdkAiManager::class);
        $openai = $sdk->instance('openai');
        $this->assertSame('openai', $ai->provider()->name());

        // Simulate a different request writing, with the original worker
        // retaining both provider managers and a populated resolution scope.
        $writer = new ManageGlobalSettings(new GlobalSettingsResolver);
        $this->assertSame('ok', $writer->change('ai.default', 'set', null, 1, 'openrouter'));
        $this->assertSame('ok', $writer->change(self::SECRET_KEY, 'set', null, 1, 'synthetic-worker-canary'));
        app()->forgetScopedInstances();

        $this->assertSame('openrouter', $ai->provider()->name());
        $this->assertSame('openai', $ai->embeddingsProvider()->name());
        $this->assertNotSame($openai, $sdk->instance('openai'));
        $this->assertSame('synthetic-worker-canary', $sdk->getInstanceConfig('openai')['key']);

        $tenants = app(AppSettingsResolver::class);
        $tenants->set('ai.provider', 'gemini', $tenant);
        $this->assertSame('gemini', $ai->provider()->name());
        $this->assertSame('openrouter', $tenants->effective('ai.provider', 'other-tenant'));
    }

    public function test_http_provider_authentication_errors_cannot_echo_the_key(): void
    {
        $key = 'synthetic-provider-header-canary';
        $writer = app(ManageGlobalSettings::class);
        $this->assertSame('ok', $writer->change(self::SECRET_KEY, 'set', null, 1, $key));
        Http::fake(['api.openai.com/*' => Http::response([
            'error' => ['message' => 'Invalid key: '.$key],
        ], 401)]);

        $response = Http::withToken(app(GlobalSettingsResolver::class)->value(self::SECRET_KEY))
            ->post('https://api.openai.com/v1/chat/completions');

        $this->assertSame(401, $response->status());
        $this->assertStringNotContainsString($key, $response->body());
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer '.$key));
    }

    public function test_chat_retrieval_consumes_platform_overrides(): void
    {
        $writer = app(ManageGlobalSettings::class);
        $this->assertSame('ok', $writer->change('kb.default_limit', 'set', null, 1, 21));
        $this->assertSame('ok', $writer->change('kb.default_min_similarity', 'set', null, 1, 0));
        $result = new SearchResult(collect(), collect(), collect());
        $search = \Mockery::mock(KbSearchService::class);
        $search->shouldReceive('searchWithContext')
            ->once()->with('Synthetic query', 'demo', 21, 0.0, null, false, null)
            ->andReturn($result);

        $this->assertSame($result, (new ChatRetrievalService($search))->retrieve('Synthetic query', 'demo', includeAuxiliaryContext: false));
    }

    public function test_failed_audit_rolls_back_key_write_without_logging_the_payload(): void
    {
        $canary = 'synthetic-failed-write-canary';
        $this->actingAsWithoutTenant($this->user('system-admin'));
        Schema::drop('global_runtime_setting_audit');
        Log::spy();

        $this->putJson(self::URL.'/'.self::SECRET_KEY, ['action' => 'set', 'value' => $canary])
            ->assertServiceUnavailable()->assertDontSee($canary);
        $this->assertDatabaseMissing(GlobalSettingsResolver::TABLE, ['setting_key' => self::SECRET_KEY]);
        Log::shouldHaveReceived('error')->once()->with('Platform runtime settings storage operation failed.', [
            'exception_type' => \Illuminate\Database\QueryException::class,
        ]);
    }

    public function test_boot_without_tables_uses_config_fallback(): void
    {
        Schema::drop(GlobalSettingsResolver::TABLE);
        config(['ai.default' => 'openrouter']);
        app(GlobalSettingsResolver::class)->forget();
        $this->assertSame('openrouter', app(AiManager::class)->provider()->name());
        $this->actingAsWithoutTenant($this->user('system-admin'))
            ->getJson(self::URL)->assertOk()->assertJsonPath('available', false);
        $this->putJson(self::URL.'/ai.default', ['action' => 'set', 'value' => 'openai'])->assertServiceUnavailable();
    }

    private function user(string $role): User
    {
        $user = User::create([
            'name' => $role,
            'email' => $role.'@example.test',
            'password' => Hash::make('runtime-fixture-only'),
        ]);
        $user->assignRole($role);

        return $user;
    }
}
