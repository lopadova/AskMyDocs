<?php

declare(strict_types=1);

namespace Tests\Feature\Api\SystemAdmin;

use App\Ai\AiManager;
use App\Models\User;
use App\Services\RuntimeSettings\GlobalSettingsResolver;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class DeploymentSettingsControllerTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/system-admin/runtime-settings';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);
    }

    public function test_deployment_diagnostics_requires_platform_admin_and_rejects_arbitrary_selectors(): void
    {
        $this->getJson(self::API.'/deploy')->assertUnauthorized();
        foreach (['viewer', 'admin', 'super-admin'] as $role) {
            $this->actingAsWithoutTenant($this->user($role))
                ->getJson(self::API.'/deploy')->assertForbidden();
        }

        $this->actingAsWithoutTenant($this->user('system-admin'))->withHeader('X-Tenant-Id', 'foreign-tenant');
        $this->getJson(self::API.'/deploy')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson(self::API.'/deploy?key=app.key')->assertUnprocessable()
            ->assertExactJson(['status' => 'invalid']);
        $this->getJson(self::API.'/deploy/database.connections')->assertNotFound();
    }

    public function test_selection_reports_effective_sdk_values_and_exposes_only_fixed_safe_metadata(): void
    {
        $private = 'fixture-private-storage-host';
        $credential = 'fixture-only-embedding-credential';
        config([
            'ai.embeddings_provider' => 'gemini',
            'ai.providers.gemini.models.embeddings.default' => 'text-embedding-004',
            'ai.providers.gemini.key' => $credential,
            'ai.runtime_origins' => [
                'embeddings_provider' => 'env',
                'providers.gemini.models.embeddings.default' => 'default',
            ],
            'kb.embeddings_dimensions' => '1536',
            'kb.sources.disk' => 's3',
            'kb.sources.path_prefix' => "s3://{$private}/customer-documents",
            'kb.hybrid_search.fts_language' => 'italian',
            'kb.runtime_origins' => [
                'embeddings_dimensions' => 'default',
                'sources.disk' => 'env',
                'sources.path_prefix' => 'env',
            ],
            'filesystems.disks.s3.bucket' => $private,
            'filesystems.disks.s3.url' => "https://{$private}.example.test",
            'passport.private_key' => $credential,
        ]);
        Http::fake();
        $this->actingAsWithoutTenant($this->user('system-admin'));

        $response = $this->getJson(self::API.'/deploy')->assertOk()
            ->assertDontSee($credential)->assertDontSee($private)
            ->assertDontSee('passport')->assertDontSee('can_import')->assertDontSee('revision');
        $fields = $response->json('fields');
        $this->assertSame([
            'ai.embeddings_provider', 'ai.embeddings_model', 'ai.embeddings_request_dimensions',
            'kb.embeddings_dimensions', 'kb.chunk_vector_dimensions', 'kb.cache_vector_dimensions',
            'kb.sources.disk', 'kb.sources.path_prefix', 'kb.hybrid_search.fts_language', 'kb.fts_index_dictionary',
        ], array_keys($fields));
        $this->assertSame([
            'value' => app(AiManager::class)->embeddingsProvider()->name(),
            'source' => 'env', 'state' => 'available', 'selection' => 'explicit',
        ], $fields['ai.embeddings_provider']);
        $this->assertSame(['value' => 'text-embedding-004', 'source' => 'default', 'state' => 'available'], $fields['ai.embeddings_model']);
        $this->assertSame(3072, $fields['ai.embeddings_request_dimensions']['value']);
        $this->assertSame(1536, $fields['kb.embeddings_dimensions']['value']);
        $this->assertSame('s3', $fields['kb.sources.disk']['value']);
        $this->assertSame(['value' => null, 'source' => 'env', 'state' => 'hidden'], $fields['kb.sources.path_prefix']);
        $this->assertSame('unknown', $fields['kb.hybrid_search.fts_language']['source']);
        $this->assertSame('not_applicable', $fields['kb.fts_index_dictionary']['state']);
        Http::assertNothingSent();
    }

    public function test_read_only_fields_reject_valid_write_operations_even_if_an_override_row_exists(): void
    {
        config(['ai.embeddings_provider' => 'openai', 'kb.embeddings_dimensions' => 1536]);
        $this->actingAsWithoutTenant($this->user('system-admin'));
        DB::table(GlobalSettingsResolver::TABLE)->insert([
            'setting_key' => 'kb.embeddings_dimensions',
            'stored_value' => '4096',
            'revision' => 'd9852844-b220-4c65-8869-41e40d5c74b1',
        ]);
        $fields = $this->getJson(self::API.'/deploy')->assertOk()->json('fields');
        $this->assertSame(1536, $fields['kb.embeddings_dimensions']['value']);

        foreach ($fields as $key => $field) {
            foreach (['set', 'import', 'clear'] as $action) {
                $this->putJson(self::API.'/'.$key, [
                    'action' => $action, 'value' => $field['value'] ?? 'synthetic',
                    'revision' => 'd9852844-b220-4c65-8869-41e40d5c74b1', 'confirm_overwrite' => true,
                ])->assertUnprocessable()->assertExactJson(['status' => 'invalid']);
            }
        }

        $this->assertDatabaseCount(GlobalSettingsResolver::TABLE, 1);
        $this->assertDatabaseHas(GlobalSettingsResolver::TABLE, [
            'setting_key' => 'kb.embeddings_dimensions', 'stored_value' => '4096',
            'revision' => 'd9852844-b220-4c65-8869-41e40d5c74b1',
        ]);
        $this->assertDatabaseEmpty('global_runtime_setting_audit');
        $this->assertSame($fields, $this->getJson(self::API.'/deploy')->assertOk()->json('fields'));
    }

    public function test_diagnostics_stays_available_without_the_runtime_table_and_masks_custom_storage_details(): void
    {
        Schema::drop(GlobalSettingsResolver::TABLE);
        config([
            'ai.embeddings_provider' => 'regolo',
            'ai.providers.regolo.models.embeddings.default' => 'https://user:fixture-private-token@provider.test',
            'kb.sources.disk' => 'fixture-private-bucket',
            'kb.sources.path_prefix' => '',
        ]);
        $this->actingAsWithoutTenant($this->user('system-admin'));

        $response = $this->getJson(self::API.'/deploy')->assertOk()
            ->assertDontSee('fixture-private-bucket')->assertDontSee('fixture-private-token');
        $fields = $response->json('fields');
        $this->assertSame('regolo', $fields['ai.embeddings_provider']['value']);
        $this->assertSame('hidden', $fields['ai.embeddings_model']['state']);
        $this->assertSame('model_defined', $fields['ai.embeddings_request_dimensions']['state']);
        $this->assertSame('hidden', $fields['kb.sources.disk']['state']);
        $this->assertSame('none', $fields['kb.sources.path_prefix']['state']);
        $this->putJson(self::API.'/kb.sources.disk', ['action' => 'clear'])->assertUnprocessable();
    }

    public function test_provider_diagnostic_uses_inheritance_and_the_existing_automatic_fallback_order(): void
    {
        config([
            'ai.embeddings_provider' => null, 'ai.default' => 'anthropic',
            'ai.providers.openai.key' => '', 'ai.providers.openrouter.key' => 'fixture-openrouter',
            'ai.providers.regolo.key' => 'fixture-regolo', 'ai.runtime_origins' => ['default' => 'env'],
        ]);
        $this->actingAsWithoutTenant($this->user('system-admin'));

        $automatic = $this->getJson(self::API.'/deploy')->assertOk()->json('fields')['ai.embeddings_provider'];
        $this->assertSame(['value' => 'openrouter', 'source' => 'config', 'state' => 'available', 'selection' => 'automatic'], $automatic);

        config(['ai.default' => 'gemini']);
        $inherited = $this->getJson(self::API.'/deploy')->assertOk()->json('fields')['ai.embeddings_provider'];
        $this->assertSame(['value' => 'gemini', 'source' => 'env', 'state' => 'available', 'selection' => 'inherited'], $inherited);

        config(['ai.embeddings_provider' => 'anthropic']);
        $invalid = $this->getJson(self::API.'/deploy')->assertOk()->json('fields')['ai.embeddings_provider'];
        $this->assertSame(['value' => null, 'source' => 'unknown', 'state' => 'unknown'], $invalid);
    }

    private function user(string $role): User
    {
        $user = User::create([
            'name' => $role,
            'email' => $role.'-diagnostics@example.test',
            'password' => Hash::make('fixture-password'),
        ]);
        $user->assignRole($role);

        return $user;
    }
}
