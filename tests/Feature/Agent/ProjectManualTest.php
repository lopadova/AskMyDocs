<?php

declare(strict_types=1);

namespace Tests\Feature\Agent;

use App\Agent\AgentRunDeadline;
use App\Contracts\AgentRunHandler;
use App\Http\Controllers\Api\KbProjectManualController;
use App\Jobs\CompileProjectManualJob;
use App\Models\AgentRun;
use App\Models\Conversation;
use App\Models\KbAnalysisSetting;
use App\Models\KbProjectManualDocument;
use App\Models\KnowledgeDocument;
use App\Models\KnowledgeDocumentAcl;
use App\Models\ProjectMembership;
use App\Models\User;
use App\Services\Kb\Knowledge\PostPersistKnowledge;
use App\Services\Kb\ProjectManual\ProjectManualCompiler;
use App\Services\Kb\ProjectManual\ProjectManualPrompt;
use App\Services\Kb\ProjectManual\ProjectManualReader;
use App\Services\Kb\Retrieval\RetrievalFilters;
use App\Support\TenantContext;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class ProjectManualTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'project-manual.projects' => ['acme' => ['operations'], 'external' => ['operations']],
            'kb.project_isolation.enabled' => true, 'rbac.enforced' => true,
        ]);
        app(TenantContext::class)->set('acme');
    }

    public function test_projects_compile_independently_and_rebuild_only_new_versions(): void
    {
        Queue::fake();
        $actor = $this->actor();
        $doc = $this->document('Operations', 'Open an intake before assigning a case.');
        $this->document('Foreign', 'Never display this tenant content.', 'external');
        $this->actingAs($actor);
        Route::get('/api/kb/projects/{project}/wiki/home', KbProjectManualController::class);
        $url = '/api/kb/projects/operations/wiki/home';
        $this->getJson($url)->assertOk()->assertJsonPath('status', 'updating');

        app(PostPersistKnowledge::class)->dispatch($doc);
        Queue::assertPushed(CompileProjectManualJob::class, fn ($job) => $job->project === 'operations' && $job->tenant === 'acme');
        $this->compile();
        $first = KbProjectManualDocument::query()->findOrFail($doc->id);
        $this->getJson($url)->assertOk()->assertJsonFragment(['text' => 'Open an intake before assigning a case.'])
            ->assertJsonMissing(['title' => 'Foreign']);

        $this->travel(1)->minutes();
        $this->compile();
        $this->assertSame($first->updated_at->toIso8601String(), $first->fresh()->updated_at->toIso8601String());
        $body = 'Verify the intake before assigning a case.';
        $doc->update(['version_hash' => hash('sha256', $body)]);
        $doc->chunks()->update(['chunk_text' => $body, 'chunk_hash' => hash('sha256', $body)]);
        $this->getJson($url)->assertOk()->assertJsonPath('status', 'updating');
        $this->compile();
        $this->getJson($url)->assertOk()->assertJsonFragment(['text' => $body]);

        $doc->delete();
        $this->getJson($url)->assertOk()->assertJsonPath('status', 'empty');
        $this->actingAs(User::create(['name' => 'Outsider', 'email' => 'outside-manual@example.test', 'password' => 'password']));
        $this->getJson($url)->assertNotFound();
    }

    public function test_reader_rechecks_document_acl_and_the_turn_filters(): void
    {
        $actor = $this->actor();
        $private = $this->document('Restricted content', 'Private text.', restricted: true);
        $visible = $this->document('Team procedure', 'Shared text.');
        $this->compile();
        $reader = app(ProjectManualReader::class);
        $unfiltered = $reader->read('acme', 'operations', $actor, RetrievalFilters::forLegacyProject('operations'), true);
        $this->assertSame([$visible->id], array_values(array_unique(array_column([...$unfiltered['core'], ...$unfiltered['recent']], 'document_id'))));

        $filtered = $reader->read('acme', 'operations', $actor, new RetrievalFilters(projectKeys: ['operations'], docIds: [$private->id]), true);
        $this->assertSame([], [...$filtered['core'], ...$filtered['recent']]);
        $filtered = $reader->read('acme', 'operations', $actor, new RetrievalFilters(projectKeys: ['operations'], folderGlobs: ['other/**']), true);
        $this->assertSame([], [...$filtered['core'], ...$filtered['recent']]);
    }

    public function test_an_admin_can_queue_creation_or_refresh_from_already_indexed_sources(): void
    {
        Queue::fake();
        config(['project-manual.projects' => []]);
        $this->seed(RbacSeeder::class);
        $actor = $this->actor();
        KbAnalysisSetting::create(['tenant_id' => 'acme', 'project_key' => 'operations', 'enabled' => false]);
        $doc = $this->document('Old intake procedure', 'Record the request before assignment.', imported: now()->subMonth());
        $foreign = $this->document('Foreign', 'Never compile another tenant.', 'external');
        $url = '/api/kb/projects/operations/wiki/home';
        $refresh = '/api/admin/kb/projects/operations/wiki/home/refresh';
        Route::get('/api/kb/projects/{project}/wiki/home', KbProjectManualController::class);
        Route::post('/api/admin/kb/projects/{project}/wiki/home/refresh', [KbProjectManualController::class, 'refresh']);

        $this->actingAs($actor)->getJson($url)->assertNotFound();
        $this->postJson($refresh)->assertForbidden();
        Queue::assertNothingPushed();

        $actor->assignRole('admin');
        $this->getJson($url)->assertOk()->assertJsonPath('status', 'not_enabled')
            ->assertJsonPath('can_refresh', true)->assertJsonPath('needs_refresh', true);
        $this->postJson('/api/admin/kb/projects/other/wiki/home/refresh')->assertNotFound();
        $this->postJson($refresh)->assertAccepted()->assertJsonPath('status', 'queued');
        $this->assertDatabaseHas('kb_analysis_settings', [
            'tenant_id' => 'acme', 'project_key' => 'operations', 'enabled' => false, 'project_manual_enabled' => true,
        ]);
        $this->assertDatabaseMissing('kb_analysis_settings', ['tenant_id' => 'external', 'project_key' => 'operations']);
        Queue::assertPushed(CompileProjectManualJob::class, fn ($job) => $job->tenant === 'acme'
            && $job->project === 'operations' && $job->delay === 0);

        $this->compile();
        $this->getJson($url)->assertOk()->assertJsonPath('needs_refresh', false)
            ->assertJsonFragment(['text' => 'Record the request before assignment.']);
        $this->postJson($refresh)->assertOk()->assertJsonPath('status', 'current');
        Queue::assertPushed(CompileProjectManualJob::class, 1);
        $this->assertDatabaseMissing('kb_project_manual_documents', ['document_id' => $foreign->id]);

        $replacement = 'Check the request before assignment.';
        $doc->update(['version_hash' => hash('sha256', $replacement)]);
        $doc->chunks()->update(['chunk_text' => $replacement, 'chunk_hash' => hash('sha256', $replacement)]);
        $this->getJson($url)->assertOk()->assertJsonPath('needs_refresh', true);
        $this->postJson($refresh)->assertAccepted();
        $this->compile();
        $this->getJson($url)->assertOk()->assertJsonPath('needs_refresh', false)->assertJsonFragment(['text' => $replacement]);
        $this->assertSame(1, $doc->chunks()->count());
    }

    #[TestWith([8000])]
    #[TestWith([16000])]
    #[TestWith([32000])]
    public function test_prompt_limits_preserve_the_existing_two_call_budget(int $limit): void
    {
        config(['project-manual.tokens' => $limit, 'agent.two_call_search.interpretation_tokens' => 4000]);
        $entries = array_map(fn ($i) => ['id' => hash('sha256', (string) $i), 'category' => 'procedures', 'title' => 'Procedure '.$i,
            'text' => str_repeat('Check the submitted request before assigning a responsible contact. ', 22),
            'heading' => 'Intake', 'imported_at' => null], range(1, 100));
        $manual = ['core' => $entries, 'recent' => [], 'invoice_ids' => []];
        $packer = app(ProjectManualPrompt::class);
        $schema = ['required' => [], 'properties' => []];
        $packed = $packer->append($manual, 'Interpret the request.', '{}', $schema, 'openrouter', 'openai/gpt-4o-mini', false);
        $this->assertNotNull($packed);
        $this->assertLessThanOrEqual($limit, $packed['tokens']);
        $this->assertGreaterThan($limit - 1000, $packed['tokens']);
        $this->assertSame([$entries[0]['id']], ProjectManualPrompt::selection(['m1'], $packed['ids']));
        $this->assertSame([], ProjectManualPrompt::selection(['invalid'], $packed['ids']));
        $compact = $packer->append($manual, str_repeat('Existing interpretation instructions. ', 500), '{}',
            $schema, 'openrouter', 'openai/gpt-4o-mini', true);
        $this->assertNull($compact);
    }

    #[TestWith(['quick'])]
    #[TestWith(['midstream'])]
    #[TestWith(['overview'])]
    #[TestWith(['invoices'])]
    #[TestWith(['total'])]
    #[TestWith(['revoked'])]
    public function test_chat_streams_only_reauthorized_manual_passages_and_skips_planning_for_simple_definitions(string $scenario): void
    {
        config(['queue.default' => 'redis', 'ai.default' => 'openrouter', 'ai.question_preprocessor.provider' => 'openrouter',
            'ai.providers.openrouter.key' => 'fixture', 'reasoning.enabled' => true, 'reasoning.selective_validation' => false,
            'agent.waves.combined_initial_planning' => false, 'agent.two_call_search.enabled' => false,
            'kb.investigation.enabled' => true]);
        Queue::fake();
        $actor = $this->actor();
        $quick = in_array($scenario, ['quick', 'midstream'], true);
        $doc = $quick ? $this->document('ExampleStudio', 'ExampleStudio permette di creare immagini per cataloghi.')
            : $this->document('Team procedure', 'Open an intake before assigning a case.');
        $this->document('Secret', 'Do not reveal this passage to the model.', restricted: true);
        foreach (range(1, 4) as $index) {
            $this->document('Fattura F-00'.$index, 'Fattura F-00'.$index.' del 28/11/2026. Totale 45 EUR.', imported: now()->subDays(5 - $index));
        }
        $this->compile();
        $question = match ($scenario) {
            'quick', 'midstream' => 'A cosa serve ExampleStudio?',
            'invoices' => 'Quali sono le ultime tre fatture importate?',
            'total' => 'Qual è il totale fatturato a novembre?',
            default => 'Come funziona il progetto?',
        };
        $run = $this->runFor($actor, $question);
        $snapshot = app(\App\Agent\AgentProjectManual::class)->load($run, \App\Agent\AgentExecutionContext::fromRun($run));
        $this->assertSame('ready', $snapshot['status'] ?? null);
        $this->assertNotNull(app(ProjectManualPrompt::class)->append(
            $snapshot, 'Interpreter', '{}', ['required' => [], 'properties' => []], 'openrouter', 'openai/gpt-4o-mini', false));
        if ($quick) {
            $manual = app(\App\Agent\AgentProjectManual::class);
            foreach (['A cosa serve ExampleStudio e quanto costa?', 'A cosa serve AltroProdotto?', 'A cosa serve F-004?'] as $other) {
                $this->assertNull($manual->overview($run, $snapshot, $other));
            }
        }
        $calls = [];
        $seen = [];
        $ai = \Mockery::mock(\App\Ai\AiManager::class)->makePartial();
        $ai->shouldReceive('chatWithHistory')->times(in_array($scenario, ['total', 'revoked'], true) ? 0 : 1)
            ->andReturnUsing(function ($system, $messages, $options) use ($scenario, $actor, $doc) {
                $this->assertStringNotContainsString('Do not reveal this passage', json_encode($messages));
                $this->assertStringContainsString('esclusivamente in italiano', $system);
                $this->assertStringContainsString('Rispondi in italiano', end($messages)['content']);
                $this->assertStringContainsString('Fonte 1', $messages[1]['content']);
                if ($scenario === 'quick') {
                    $this->assertStringContainsString('Answer layout (overview)', $system);
                    $this->assertStringContainsString('UN SOLO paragrafo', end($messages)['content']);
                }
                if ($scenario === 'invoices') {
                    $this->assertStringNotContainsString('UN SOLO paragrafo', end($messages)['content']);
                }
                if ($scenario === 'midstream') {
                    KnowledgeDocumentAcl::create(['tenant_id' => 'acme', 'knowledge_document_id' => $doc->id,
                        'subject_type' => 'user', 'subject_id' => (string) $actor->id, 'permission' => 'view', 'effect' => 'deny']);
                }
                $draft = match ($scenario) {
                    'invoices' => 'F-004, F-003 e F-002. [[F:1,2,3]]',
                    'overview' => 'Apri la pratica prima di assegnarla. [[F:1]]',
                    default => 'ExampleStudio crea immagini per cataloghi. [[F:1]]',
                };
                foreach (mb_str_split($draft, 4) as $delta) ($options['on_text_delta'])($delta);
                return new \App\Ai\AiResponse($draft, 'fake', 'fake-agent', finishReason: 'stop');
            });
        $this->app->instance(\App\Ai\AiManager::class, $ai);
        Http::preventStrayRequests();
        Http::fake(['openrouter.ai/api/v1/chat/completions' => function (Request $request) use (&$calls, &$seen, $scenario, $question, $actor, $doc) {
            $calls[] = data_get($request->data(), 'response_format.json_schema.name');
            $this->assertSame('chat_question_understanding', end($calls));
            $messages = collect($request->data()['messages'])->pluck('content')->implode("\n");
            $this->assertStringNotContainsString('Do not reveal this passage', $messages);
            $seen = collect($request->data()['messages'])->map(fn ($message) => json_decode($message['content'], true))->filter()->all();
            $procedures = collect($seen)->flatMap(fn ($body) => $body['recent_project_passages'] ?? $body['project_manual_passages'] ?? [])
                ->firstWhere('title', 'Team procedure');
            $selection = $scenario === 'invoices' ? [] : (isset($procedures['id']) ? [$procedures['id']] : []);
            if ($scenario === 'revoked' && count($calls) === 1) {
                KnowledgeDocumentAcl::create(['tenant_id' => 'acme', 'knowledge_document_id' => $doc->id,
                    'subject_type' => 'user', 'subject_id' => (string) $actor->id, 'permission' => 'view', 'effect' => 'deny']);
            }

            return Http::response(['model' => 'openai/gpt-4o-mini', 'usage' => ['prompt_tokens' => 6500, 'completion_tokens' => 100],
                'choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode(array_filter(
                    $this->interpretation($question, $selection, $scenario === 'invoices' ? 3 : null),
                    fn ($key) => $key !== 'project_manual_selection' || data_get($request->data(), 'response_format.json_schema.schema.properties.project_manual_selection') !== null,
                    ARRAY_FILTER_USE_KEY), JSON_THROW_ON_ERROR)]]]]);
        }]);

        app(AgentRunDeadline::class)->within($run, now(), 90, fn () => app(AgentRunHandler::class)->handle($run));
        $run->refresh();
        $this->assertSame($quick ? [] : ['chat_question_understanding'], $calls, json_encode([$seen, data_get($run->result_json, 'question_understanding.failure_details')]));
        $this->assertSame(0, $run->toolExecutions()->count());
        if (in_array($scenario, ['total', 'revoked'], true)) {
            $this->assertNotSame('project_manual', data_get($run->result_json, 'response.grounding.route'));
            $this->assertSame('reassess', data_get($run->result_json, 'session_research.state'));
            return;
        }
        if ($scenario === 'midstream') {
            $this->assertSame(AgentRun::STATUS_PARTIAL, $run->status);
            $this->assertSame([], data_get($run->result_json, 'response.citations'));
            $this->assertFalse($run->events()->where('type', 'synthesis.snapshot')->exists());
            return;
        }
        $this->assertTrue($run->events()->where('type', 'synthesis.snapshot')->exists(), $run->status.' '.$run->error_code);
        $this->assertSame(AgentRun::STATUS_COMPLETED, $run->status, json_encode([$seen, data_get($run->result_json, 'question_understanding')]));
        $this->assertSame('project_manual', data_get($run->result_json, 'response.grounding.route'));
        if ($scenario === 'invoices') {
            $this->assertSame(['Fattura F-004', 'Fattura F-003', 'Fattura F-002'], array_column($run->result_json['response']['citations'], 'title'));
        } else {
            $this->assertSame($doc->id, data_get($run->result_json, 'response.citations.0.document_id'));
            $this->assertStringContainsString($quick ? 'ExampleStudio crea' : 'Apri la pratica', data_get($run->result_json, 'response.answer'));
        }
    }

    public function test_catalog_follow_up_counts_distinct_visible_products_without_another_search(): void
    {
        Queue::fake();
        Http::preventStrayRequests();
        $actor = $this->actor();
        $this->document('example-studio-presentazione-prodotto', 'Example Studio');
        $this->document('Scheda prodotto Example Studio', 'A duplicate');
        $this->document('Orbit product overview', 'Another product');
        $this->document('Guida commerciale', 'General introduction');
        $this->document('Hidden product overview', 'Restricted', restricted: true);
        $this->document('Foreign product overview', 'Foreign', tenant: 'external');
        $run = $this->runFor($actor, 'A cosa serve Example Studio?');
        $run->conversation->messages()->create(['role' => 'assistant', 'content' => 'Example Studio']);
        $next = $run->conversation->messages()->create(['role' => 'user', 'content' => 'quanti software abbiamo a disposizione?']);
        $run->forceFill(['input_json' => [...$run->input_json, 'question' => $next->content, 'user_message_id' => $next->id]])->save();
        app(AgentRunDeadline::class)->within($run, now(), 90, fn () => app(AgentRunHandler::class)->handle($run));
        $run->refresh();
        $this->assertSame(AgentRun::STATUS_COMPLETED, $run->status, $run->error_code ?? '');
        $answer = $run->result_json['response'];
        $this->assertSame(2, $answer['grounding']['aggregation']['count']);
        $this->assertCount(2, $answer['citations']);
        $this->assertStringContainsString('Example Studio una sola volta', $answer['answer']);
        $this->assertStringContainsString('Orbit', $answer['answer']);
        $this->assertStringNotContainsString('Hidden', json_encode($answer));
        $this->assertStringNotContainsString('Foreign', json_encode($answer));
        $this->assertSame(3, $run->events()->where('type', 'synthesis.snapshot')->count());
        $this->assertSame(0, $run->toolExecutions()->count());
        $follow = $run->conversation->messages()->create(['role' => 'user', 'content' => 'quali sono?']);
        $run->input_json = [...$run->input_json, 'user_message_id' => $follow->id];
        $this->assertSame('products', \App\Agent\AgentCatalogInventory::resolve($run, $follow->content));
        Http::assertNothingSent();
    }

    public function test_inventory_never_converts_live_or_qualified_requests_to_document_counts(): void
    {
        foreach (['quali licenze sono attive?', 'quanti prodotti abbiamo in magazzino?', 'quanti software abbiamo nel team oggi?',
            'quanti moduli ha Example Studio?', 'quanti software abbiamo e quanto costano?', 'quanti clienti abbiamo?'] as $question) {
            $this->assertNull(\App\Agent\AgentCatalogInventory::intent($question));
        }
        $this->assertSame('documents', \App\Agent\AgentCatalogInventory::intent('How many documents do we have?'));
        $this->assertSame('manuals', \App\Agent\AgentCatalogInventory::intent('Elenca i manuali'));
        $this->assertSame('modules', \App\Agent\AgentCatalogInventory::intent('Quali moduli sono disponibili?'));
        $this->assertNull(\App\Agent\AgentCatalogInventory::identity('manuale-istruzioni-example', 'products'));
    }

    public function test_list_selection_only_shortcuts_unqualified_references(): void
    {
        foreach (['Descrivi ognuno' => 'all', 'Describe each one' => 'all', 'Confrontali' => 'compare',
            'Il secondo?' => 1, 'Describe the third one' => 2, 'A cosa serve il primo?' => 0,
            'Quanto costa il secondo?' => null, 'Descrivi ciascuno dei clienti' => null, 'Come funziona?' => null] as $q => $expected) {
            $this->assertSame($expected, \App\Agent\AgentListFollowUp::selection($q), $q);
        }
    }

    #[TestWith(['alias'])]
    #[TestWith(['seven'])]
    #[TestWith(['all'])]
    #[TestWith(['wrong'])]
    #[TestWith(['revoked'])]
    #[TestWith(['ordinal'])]
    public function test_list_follow_up_reuses_order_and_checks_each_citation(string $mode): void
    {
        Queue::fake();
        Http::preventStrayRequests();
        $actor = $this->actor();
        $doc = $this->document('Orbit product overview', ($mode === 'alias' ? 'Altair' : 'Orbit').' gestisce gli ordini e organizza le spedizioni.');
        $this->document('Alpha product overview', 'Alpha gestisce le presenze dei dipendenti.');
        $this->document('Private product overview', 'Restricted', restricted: true);
        $extra = $mode === 'seven' ? ['Pico', 'Quartz', 'Red', 'Site', 'Tune'] : [];
        foreach ($extra as $name) $this->document($name.' product overview', $name.' genera report di vendita per il negozio.');
        $first = $this->runFor($actor, 'Quanti software abbiamo a disposizione?');
        $execute = fn ($run) => app(AgentRunDeadline::class)->within($run, now(), 90, fn () => app(AgentRunHandler::class)->handle($run));
        $execute($first);
        $this->document('Beta product overview', 'Not in previous list');
        $q = $mode === 'ordinal' ? 'A cosa serve il secondo?' : 'Mi fai una breve descrizione di ciascuno e mi dici a cosa serve?';
        $next = $first->conversation->messages()->create(['role' => 'user', 'content' => $q]);
        $run = $first->replicate();
        $run->forceFill(['run_id' => (string) Str::uuid(), 'status' => AgentRun::STATUS_QUEUED, 'result_json' => [],
            'started_at' => null, 'completed_at' => null, 'counters_json' => [], 'input_json' => [
                ...$first->input_json, 'question' => $q, 'user_message_id' => $next->id]])->save();
        $ai = \Mockery::mock(\App\Ai\AiManager::class)->makePartial();
        $ai->shouldReceive('chatWithHistory')->once()->andReturnUsing(function ($system, $messages, $options) use ($mode, $doc, $actor, $extra) {
            $this->assertSame(1, substr_count($system, 'Answer layout (items)'));
            $this->assertStringNotContainsString('Private', json_encode($messages));
            $this->assertStringNotContainsString('Beta', json_encode($messages));
            $this->assertStringContainsString($mode === 'alias' ? 'Altair gestisce' : 'Orbit gestisce', json_encode($messages));
            if ($mode === 'revoked') {
                KnowledgeDocumentAcl::create(['tenant_id' => 'acme', 'knowledge_document_id' => $doc->id,
                    'subject_type' => 'user', 'subject_id' => (string) $actor->id, 'permission' => 'view', 'effect' => 'deny']);
            }
            $draft = $mode === 'ordinal' ? '**Orbit** gestisce gli ordini. [[F:1]]'
                : "**Alpha** gestisce le presenze. [[F:1]]\n\n**Orbit** gestisce gli ordini. ".($mode === 'wrong' ? '[[F:1]]' : '[[F:2]]');
            if ($mode === 'alias') $draft = "Gestisce le presenze dei dipendenti. [[F:1]]\n\nLa scheda presenta Altair per gestire gli ordini. [[F:2]]";
            foreach ($extra as $i => $name) $draft .= "\n\n**".$name.'** genera report di vendita. [[F:'.($i + 3).']]';
            foreach (mb_str_split($draft, 5) as $delta) ($options['on_text_delta'])($delta);
            return new \App\Ai\AiResponse($draft, 'fake', 'fake-agent', finishReason: 'stop');
        });
        $this->app->instance(\App\Ai\AiManager::class, $ai);
        $execute($run);
        $run->refresh();
        $this->assertSame(in_array($mode, ['wrong', 'revoked']) ? 'partial' : 'completed', $run->status, $run->error_code ?? '');
        $answer = $run->result_json['response'];
        $this->assertSame($mode === 'revoked' ? 0 : (in_array($mode, ['ordinal', 'wrong']) ? 1 : 2 + count($extra)), count($answer['citations']));
        if ($mode === 'alias') $this->assertStringContainsString('**Orbit** — La scheda presenta Altair', $answer['answer']);
        if ($mode === 'wrong') $this->assertStringContainsString('non verificata per Orbit', $answer['answer']);
        if ($mode === 'revoked') $this->assertStringNotContainsString('Orbit', json_encode($answer));
        if ($mode === 'all' || $extra) $this->assertSame(2 + count($extra), $run->events()->where('type', 'synthesis.snapshot')->count());
        if ($mode === 'ordinal') $this->assertStringNotContainsString('Alpha', $answer['answer']);
        Http::assertNothingSent();
    }

    private function actor(): User
    {
        $actor = User::create(['name' => 'Reader', 'email' => 'manual-reader@example.test', 'password' => 'password']);
        ProjectMembership::create(['tenant_id' => 'acme', 'project_key' => 'operations', 'user_id' => $actor->id, 'role' => 'member']);
        return $actor;
    }

    private function document(string $title, string $text, string $tenant = 'acme', bool $restricted = false, ?\DateTimeInterface $imported = null): KnowledgeDocument
    {
        $hash = hash('sha256', $text);
        $document = KnowledgeDocument::create(['tenant_id' => $tenant, 'project_key' => 'operations', 'source_type' => 'text',
            'title' => $title, 'source_path' => Str::slug($title).'.txt', 'status' => 'active', 'indexed_at' => $imported ?? now(),
            'document_hash' => $hash, 'version_hash' => $hash, 'source_acl_enforced_at' => $restricted ? now() : null]);
        $document->chunks()->create(['tenant_id' => $tenant, 'project_key' => 'operations', 'chunk_order' => 0,
            'chunk_text' => $text, 'chunk_hash' => $hash]);
        return $document;
    }

    private function compile(): void
    {
        app(ProjectManualCompiler::class)->compile('acme', 'operations', 20);
    }

    private function runFor(User $actor, string $question): AgentRun
    {
        $conversation = Conversation::create(['tenant_id' => 'acme', 'user_id' => $actor->id, 'project_key' => 'operations']);
        $message = $conversation->messages()->create(['role' => 'user', 'content' => $question]);

        return AgentRun::create(['run_id' => Str::uuid()->toString(), 'tenant_id' => 'acme', 'project_key' => 'operations',
            'channel' => 'chat', 'actor_type' => 'user', 'actor_id' => (string) $actor->id, 'user_id' => $actor->id,
            'conversation_id' => $conversation->id, 'locale' => 'it-IT', 'timezone' => 'Europe/Rome',
            'status' => AgentRun::STATUS_QUEUED, 'input_json' => ['question' => $message->content, 'user_message_id' => $message->id,
                'session_evidence' => true, 'concurrent_session' => true],
            'budget_json' => [], 'counters_json' => [], 'result_json' => []]);
    }

    private function interpretation(string $question, array $selection, ?int $quantity): array
    {
        $inferredInvoiceIds = $quantity === null ? [] : ['F-004', 'F-003', 'F-002'];
        $focus = ['topic' => 'project information', 'identifiers' => $inferredInvoiceIds, 'aspect' => 'overview', 'fields' => ['*']];
        $delivery = ['kind' => 'answer', 'quantity' => $quantity, 'freshness' => 'source_context'];

        return ['language' => 'it', 'intent' => $question, 'action' => 'research', 'kb_queries' => [$question], 'mentions' => [],
            'references_previous_turn' => false, 'focus' => $focus,
            'subquestions' => [$focus + ['question' => $question, 'kb_queries' => [$question], 'context_mode' => 'new',
                'requires_research' => true, 'deliverable' => $delivery]], 'context_mode' => 'new', 'requires_research' => true,
            'requires_composition' => false, 'follow_up_target' => 'sources', 'deliverable' => $delivery,
            'resolved_references' => $inferredInvoiceIds,
            'transition' => 'new', 'needs_clarification' => false, 'clarification' => '', 'project_manual_selection' => $selection];
    }
}
