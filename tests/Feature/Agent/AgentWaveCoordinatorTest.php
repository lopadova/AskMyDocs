<?php

declare(strict_types=1);

namespace Tests\Feature\Agent;

use App\Agent\AgentContextGenerator;
use App\Agent\AgentExecutionContext;
use App\Agent\AgentLoop;
use App\Agent\AgentRunDeadline;
use App\Agent\Evidence\AgentSessionEvidence;
use App\Agent\Tools\AgentToolActionResult;
use App\Agent\Waves\AgentWaveExecutor;
use App\Ai\AiManager;
use App\Ai\AiResponse;
use App\Contracts\AgentRunHandler;
use App\Jobs\ExecuteAgentRunJob;
use App\Models\AgentRun;
use App\Models\Conversation;
use App\Models\User;
use App\Support\TenantContext;
use Padosoft\AskMyDocsConnectorBase\Support\TenantContext as ConnectorTenantContext;
use Padosoft\AskMyDocsConnectorMcp\Models\McpConnection;
use Padosoft\AskMyDocsConnectorMcp\Models\McpConnectionTool;
use Padosoft\AskMyDocsConnectorMcp\Models\McpServerDefinition;
use App\Services\Kb\Investigation\KbInvestigationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Padosoft\AskMyDocsConnectorApi\Models\ApiConnector;
use Padosoft\AskMyDocsConnectorApi\Models\ApiRoute;
use Tests\TestCase;

final class AgentWaveCoordinatorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent.waves.enabled' => true, 'kb.investigation.enabled' => true,
            'reasoning.enabled' => true, 'reasoning.parallel_research' => true]);
    }

    public function test_research_is_planned_before_retrieval_and_siblings_join_before_replanning(): void
    {
        $this->route('get_orders');
        $this->route('get_followup');
        $this->mcpTool();
        $run = $this->makeRun();
        $investigation = Mockery::mock(KbInvestigationService::class);
        $investigation->shouldNotReceive('investigate');
        $this->app->instance(KbInvestigationService::class, $investigation);

        $phase = 'initial';
        $executor = Mockery::mock(AgentWaveExecutor::class);
        $executor->shouldReceive('run')->twice()->andReturnUsing(function (array $tasks) use (&$phase, $run) {
            if ($phase === 'planned') {
                $this->assertCount(3, $tasks);
                $this->assertSame(3, $run->toolExecutions()->count(), 'All executions must be registered before dispatch.');
                $phase = 'joined';
                $keys = array_keys($tasks);
                return [
                    $keys[2] => new AgentToolActionResult(['error' => 'mcp_remote_error'], 0, false, 'mcp_remote_error'),
                    $keys[1] => new AgentToolActionResult(['order' => ['id' => 'ORDER-42']], 1),
                    $keys[0] => new AgentToolActionResult(['documents' => []], 0),
                ];
            }
            $this->assertSame('replanned', $phase);
            $this->assertCount(1, $tasks);
            $phase = 'dependent_joined';
            return [array_key_first($tasks) => new AgentToolActionResult(['order' => ['id' => 'ORDER-43']], 1)];
        });
        $this->app->instance(AgentWaveExecutor::class, $executor);

        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->times(3)->andReturnUsing(function ($system, $messages) use (&$phase) {
            if ($phase === 'initial') {
                $phase = 'planned';
                return $this->plan(['decision' => 'tools', 'actions' => [
                    ['id' => 'kb', 'tool' => 'search_knowledge_base', 'arguments' => ['query' => 'ordine e spedizione'], 'depends_on' => [], 'purpose' => 'Search documents'],
                    $this->action('orders', 'get_orders'),
                    $this->action('shipments', 'mcp_shipments_12345678'),
                    $this->action('followup', 'get_followup', ['orders']),
                ]]);
            }
            $input = json_decode($messages[0]['content'], true, flags: JSON_THROW_ON_ERROR);
            if ($phase === 'joined') {
                $this->assertCount(3, $input['completed_actions']);
                $this->assertContains('failed', array_column($input['completed_actions'], 'status'));
                $this->assertContains('completed', array_column($input['completed_actions'], 'status'));
                $this->assertNotEmpty($input['evidence_summary']['tool_results']);
                $this->assertNotContains('followup', array_column($input['completed_actions'], 'id'));
                $phase = 'replanned';
                return $this->plan(['decision' => 'tools', 'actions' => [$this->action('followup', 'get_followup', ['orders'])]]);
            }
            $this->assertSame('dependent_joined', $phase, 'Replanning must wait for every sibling.');
            return $this->plan(['decision' => 'answer', 'actions' => []]);
        });
        $this->app->instance(AiManager::class, $ai);

        $outcome = app(AgentLoop::class)->run($run, $this->context($run));
        $this->assertSame('answer', $outcome->decision, json_encode([$outcome->stopReason, $outcome->completedActions, $run->fresh()->counters_json]));
        $this->assertSame(4, $run->fresh()->counters_json['logical_calls']);
        $this->assertSame(2, $run->fresh()->counters_json['physical_calls']);
        $this->assertCount(4, $outcome->completedActions);
        $this->assertSame(1, AgentRun::query()->count(), 'Subquestions must not spawn autonomous research runs.');
        $started = $run->events()->where('type', 'tool.started')->orderBy('sequence')->get()
            ->map(fn ($event) => data_get($event->payload_json, 'data.execution_id'))->all();
        $this->assertSame($run->toolExecutions()->orderBy('logical_index')->pluck('id')->all(), $started);
    }

    #[DataProvider('knowledgeIntents')]
    public function test_web_turn_dispatches_kb_once_per_distinct_intent(array $queries, float $verdict, int $expected, int $decisions): void
    {
        $this->route('get_orders');
        $run = $this->makeRun();
        $run->update(['input_json' => [...$run->input_json, 'question' => implode(' e ', $queries), 'session_evidence' => true, 'web_text_turn' => true]]);
        config(['agent.waves.semantic_kb_dedup' => true, 'agent.waves.process_concurrency' => 10]);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake(['https://openrouter.ai/api/alpha/decisions' => function ($request) use ($verdict) {
            if ($verdict < 0) return \Illuminate\Support\Facades\Http::response([], 503);
            $answers = [];
            foreach ($request['questions'] as $key => $_) $answers[$key] = ['type' => 'noul', 'noul' => $verdict];
            return \Illuminate\Support\Facades\Http::response(['id' => 'fixture', 'model' => 'fake-jev', 'answers' => $answers]);
        }]);
        $actions = array_map(fn ($index, $query) => ['id' => 'kb'.$index, 'tool' => 'search_knowledge_base',
            'arguments' => ['query' => $query], 'depends_on' => [], 'purpose' => 'Retrieve the requested evidence'], array_keys($queries), $queries);
        $executor = Mockery::mock(AgentWaveExecutor::class);
        $executor->shouldReceive('run')->once()->andReturnUsing(function (array $tasks) use ($expected) {
            $this->assertCount($expected + 1, $tasks, 'All independent KB intents and API start in the same wave.');
            return array_map(fn () => new AgentToolActionResult(['documents' => []], 0), $tasks);
        });
        $this->app->instance(AgentWaveExecutor::class, $executor);
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->andReturn(
            $this->plan(['decision' => 'tools', 'actions' => [...$actions, $this->action('orders', 'get_orders'), $this->action('duplicate', 'get_orders')]]),
            $this->plan(['decision' => 'answer', 'actions' => []]),
        );
        $this->app->instance(AiManager::class, $ai);
        app(AgentContextGenerator::class)->generate($run, $this->context($run), null);
        $executions = $run->toolExecutions()->get();
        $this->assertSame($expected, $executions->where('tool_name', 'search_knowledge_base')->where('status', 'completed')->count());
        $this->assertSame(1, $executions->where('tool_name', 'get_orders')->where('status', 'completed')->count());
        $this->assertSame(1, $executions->where('error_code', 'duplicate_call_avoided')->count());
        $this->assertSame(count($queries) - $expected, $executions->where('error_code', 'duplicate_knowledge_intent')->count());
        \Illuminate\Support\Facades\Http::assertSentCount($decisions);
    }

    public static function knowledgeIntents(): array
    {
        return [
            'single return' => [['come fare un reso'], .99, 1, 0],
            'paraphrases' => [['come fare un reso', 'qual è la procedura per restituire un prodotto'], .99, 1, 1],
            'two orders' => [['email ordine 123', 'email ordine 456'], .99, 2, 0],
            'unrelated' => [['procedura resi', 'ferie annuali'], .01, 2, 1],
            'different filters' => [['reso nelle email 2025', 'reso nelle email 2026'], .99, 2, 0],
            'different sources' => [['procedura reso nelle email', 'procedura reso nei manuali'], .99, 2, 0],
            'negation' => [['resi ammessi', 'resi non ammessi'], .99, 2, 0],
            'decision unavailable' => [['procedura resi', 'procedure reclami'], -1, 2, 1],
            'uncertain' => [['procedura resi', 'procedure reclami'], .70, 2, 1],
            'exact' => [['procedura reso', 'procedura reso'], .99, 1, 0],
        ];
    }

    public function test_intent_history_is_scoped_to_effective_filters_and_survives_replanning(): void
    {
        $run = $this->makeRun();
        $run->update(['input_json' => [...$run->input_json, 'filters' => ['source_types' => ['email']]]]);
        $dedup = app(\App\Agent\Waves\AgentKnowledgeIntentDeduplicator::class);
        $scope = $dedup->scope($run, $this->context($run));
        $run->toolExecutions()->create(['logical_index' => 1, 'tool_name' => 'search_knowledge_base',
            'tool_kind' => 'knowledge', 'status' => 'completed', 'arguments_json' => ['query' => 'procedura reso'],
            'result_meta_json' => ['knowledge_scope' => $scope, 'knowledge_purpose' => 'Read'], 'completed_at' => now()]);
        $plan = new \App\Agent\Planning\AgentPlan('tools', [
            new \App\Agent\Planning\AgentPlannedAction('later', 'search_knowledge_base', ['query' => 'procedura reso'], [], 'Read'),
        ], new \App\Agent\AgentProgress(0, 1, 1, 1));
        $this->assertArrayHasKey('later', $dedup->duplicates($run, $this->context($run), $plan, $scope));
        $run->update(['input_json' => [...$run->input_json, 'filters' => ['source_types' => ['pdf']]]]);
        $newScope = $dedup->scope($run, $this->context($run));
        $this->assertNotSame($scope, $newScope);
        $this->assertSame([], $dedup->duplicates($run, $this->context($run), $plan, $newScope));
    }

    public function test_semantic_intent_is_not_repeated_by_a_later_plan(): void
    {
        $run = $this->makeRun();
        $run->update(['input_json' => [...$run->input_json, 'question' => 'Come fare un reso?', 'session_evidence' => true, 'web_text_turn' => true]]);
        config(['agent.waves.semantic_kb_dedup' => true]);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake(['https://openrouter.ai/api/alpha/decisions' =>
            \Illuminate\Support\Facades\Http::response(['id' => 'fixture', 'model' => 'fake', 'answers' => ['equivalent_0' => ['type' => 'noul', 'noul' => .99]]])]);
        $action = fn ($id, $query) => ['id' => $id, 'tool' => 'search_knowledge_base', 'arguments' => ['query' => $query],
            'depends_on' => [], 'purpose' => 'Document the return procedure'];
        $executor = Mockery::mock(AgentWaveExecutor::class);
        $executor->shouldReceive('run')->once()->andReturn(['first' => new AgentToolActionResult(['documents' => []], 0)]);
        $this->app->instance(AgentWaveExecutor::class, $executor);
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->andReturn(
            $this->plan(['decision' => 'tools', 'actions' => [$action('first', 'come fare un reso')]]),
            $this->plan(['decision' => 'tools', 'actions' => [$action('later', 'procedura per restituire un prodotto')]]),
        );
        $this->app->instance(AiManager::class, $ai);
        app(AgentContextGenerator::class)->generate($run, $this->context($run), null);
        $this->assertSame(1, $run->toolExecutions()->where('tool_name', 'search_knowledge_base')->where('status', 'completed')->count());
        $this->assertSame(1, $run->toolExecutions()->where('error_code', 'duplicate_knowledge_intent')->count());
        \Illuminate\Support\Facades\Http::assertSentCount(1);
    }

    public function test_session_research_counts_the_longest_dependency_chain_after_the_old_time_limit(): void
    {
        foreach (['get_orders', 'get_customer', 'get_address', 'get_invoices'] as $tool) {
            $this->route($tool);
        }
        $run = $this->makeRun();
        $run->update(['input_json' => [...$run->input_json, 'session_evidence' => true, 'depth' => 2],
            'started_at' => now()->subHour()]);

        $executor = Mockery::mock(AgentWaveExecutor::class);
        $executor->shouldReceive('run')->once()->ordered()->withArgs(fn ($tasks) => array_keys($tasks) === ['order'])
            ->andReturn(['order' => new AgentToolActionResult(['order' => ['id' => 'ORDER-42']], 1)]);
        $executor->shouldReceive('run')->once()->ordered()->withArgs(fn ($tasks) => array_keys($tasks) === ['customer', 'address'])
            ->andReturn(['customer' => new AgentToolActionResult(['customer' => ['id' => 'CUSTOMER-A']], 1),
                'address' => new AgentToolActionResult(['address' => 'Rome'], 1)]);
        $this->app->instance(AgentWaveExecutor::class, $executor);

        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->times(3)->andReturn(
            $this->plan(['decision' => 'tools', 'actions' => [$this->action('order', 'get_orders')]]),
            $this->plan(['decision' => 'tools', 'actions' => [$this->action('customer', 'get_customer', ['order']),
                $this->action('address', 'get_address', ['order'])]]),
            $this->plan(['decision' => 'tools', 'actions' => [$this->action('invoices', 'get_invoices', ['customer', 'address'])]]),
        );
        $this->app->instance(AiManager::class, $ai);

        $this->assertSame('request_research', app(AgentLoop::class)->run($run, $this->context($run))->decision);
        $this->assertSame(0, $run->toolExecutions()->count());
        $outcome = app(AgentContextGenerator::class)->generate($run, $this->context($run), null);
        $this->assertSame('dependency_depth_limit', $outcome->stopReason);
        $this->assertSame('partial', $outcome->decision);
        $executions = $run->toolExecutions()->orderBy('logical_index')->get();
        $this->assertSame([1, 2, 2], $executions->where('status', 'completed')->map(fn ($call) => $call->result_meta_json['dependency_depth'])->values()->all());
        $this->assertSame('dependency_depth_limit', $executions->last()->error_code);
        $this->assertCount(3, $outcome->evidence->apiTools());
    }

    public function test_session_research_resumes_from_the_saved_wave_on_a_new_queue_delivery(): void
    {
        Queue::fake();
        config(['queue.default' => 'redis', 'reasoning.selective_validation' => false, 'agent.grounding.enabled' => false]);
        $this->route('get_orders');
        $run = $this->makeRun();
        $run->update(['input_json' => [...$run->input_json, 'session_evidence' => true]]);
        $executor = Mockery::mock(AgentWaveExecutor::class);
        $executor->shouldReceive('run')->once()->andReturn(['order' => new AgentToolActionResult(['order' => ['id' => 'ORDER-42', 'address' => 'Via dei Larici 18']], 1)]);
        $this->app->instance(AgentWaveExecutor::class, $executor);
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->times(3)->andReturn(
            $this->plan(['decision' => 'tools', 'actions' => [$this->action('order', 'get_orders')]]),
            $this->plan(['decision' => 'answer', 'actions' => []]),
            new AiResponse(content: '', provider: 'fake', model: 'fake-agent', toolCalls: [['name' => 'submit_agent_answer',
                'arguments' => ['completeness' => 'insufficient', 'claims' => [], 'limitations' => [], 'requires_selection' => false, 'render_table' => false]]]),
        );
        $this->app->instance(AiManager::class, $ai);
        $deadline = app(AgentRunDeadline::class);
        $handler = app(AgentRunHandler::class);

        $deadline->within($run, now(), 120, fn () => $handler->handle($run));

        $this->assertSame(AgentRun::STATUS_QUEUED, $run->fresh()->status);
        $this->assertSame('ORDER-42', data_get($run->fresh()->result_json, 'evidence.api_tools.0.result.order.id'));
        Queue::assertPushed(ExecuteAgentRunJob::class, 1);

        $deadline->within($run, now(), 120, fn () => $handler->handle($run));

        $this->assertTrue($run->fresh()->isTerminal());
        $this->assertCount(1, $run->toolExecutions()->get());
        $this->assertSame(1, $run->events()->where('type', 'run.started')->count());
        Queue::assertPushed(ExecuteAgentRunJob::class, 1);

        $followUp = $run->replicate(['result_json', 'plan_json', 'counters_json', 'completed_at', 'started_at']);
        $followUp->forceFill(['run_id' => Str::uuid()->toString(), 'status' => AgentRun::STATUS_QUEUED])->save();
        $session = app(AgentSessionEvidence::class);
        $this->assertSame('ORDER-42', data_get($session->load($followUp, $this->context($followUp)), 'api_tools.0.result.order.id'));
        $followUp->update(['input_json' => [...$followUp->input_json, 'concurrent_session' => true, 'question' => 'Dammi anche l’indirizzo del cliente.'],
            'result_json' => ['session_research' => ['state' => 'active']]]); // Reservation from before queue reassessment existed.
        $followUpAi = Mockery::mock(AiManager::class);
        $followUpAi->shouldReceive('chatWithHistory')->once()->andReturnUsing(function ($system, $messages, $options) {
            $this->assertSame('submit_agent_answer', $options['tool_choice']['function']['name']);
            $input = json_decode($messages[0]['content'], true, flags: JSON_THROW_ON_ERROR);
            $tool = $input['evidence']['api_tools'][0];
            $address = $tool['result']['order']['address'];
            return new AiResponse('', 'fake', 'test', toolCalls: [['name' => 'submit_agent_answer', 'arguments' => [
                'completeness' => 'complete', 'claims' => [['text' => $address, 'quote' => $address, 'document_id' => null,
                    'tool_execution_id' => $tool['execution_id'], 'evidence_hash' => $tool['evidence_hash']]],
                'limitations' => [], 'requires_selection' => false, 'render_table' => false]]]);
        });
        $this->app->instance(AiManager::class, $followUpAi);
        app(AgentRunHandler::class)->handle($followUp);
        $this->assertSame('reassess', $followUp->fresh()->sessionStage());
        app(AgentRunHandler::class)->handle($followUp->fresh());
        $this->assertSame('Via dei Larici 18', $followUp->conversation->messages()->where('agent_run_id', $followUp->id)->sole()->content);
        $this->assertSame(0, $followUp->toolExecutions()->count());
        $followUp->update(['input_json' => [...$followUp->input_json, 'live_sources' => ['api' => [], 'mcp' => []]]]);
        $this->assertSame([], $session->load($followUp, $this->context($followUp))['api_tools']);
    }

    public static function refinementDepths(): array
    {
        return ['depth exhausted' => [1, [1]], 'same evidence ends refinement' => [3, [1, 2]]];
    }

    #[DataProvider('refinementDepths')]
    public function test_collected_answer_targets_its_gap_and_stops_on_depth_or_no_progress(int $limit, array $depths): void
    {
        Queue::fake();
        config(['reasoning.selective_validation' => false, 'agent.grounding.enabled' => false]);
        $run = $this->makeRun();
        $this->route('get_orders');
        $this->route('get_customer');
        $run->update(['input_json' => [...$run->input_json, 'session_evidence' => true, 'concurrent_session' => true, 'depth' => $limit]]);
        $order = ['order' => ['id' => 'ORDER-42', 'customer' => 'Aurora']];
        $executor = Mockery::mock(AgentWaveExecutor::class);
        $executor->shouldReceive('run')->times(count($depths))->andReturnUsing(
            fn (array $tasks) => [array_key_first($tasks) => new AgentToolActionResult($order, 1)]
        );
        $this->app->instance(AgentWaveExecutor::class, $executor);
        $gap = 'Manca l’indirizzo del cliente Aurora.';
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->andReturnUsing(function ($system, $messages, $options) use ($gap) {
            $input = json_decode($messages[0]['content'], true, flags: JSON_THROW_ON_ERROR);
            if ($options['tool_choice']['function']['name'] === 'submit_agent_answer') {
                return new AiResponse('', 'fake', 'test', toolCalls: [['name' => 'submit_agent_answer',
                    'arguments' => ['completeness' => 'insufficient', 'claims' => [], 'limitations' => [$gap],
                        'requires_selection' => false, 'render_table' => false]]]);
            }
            $history = $input['completed_actions'];
            $feedback = data_get(json_decode($input['turn_context'], true), 'session_context_gap.limitations', []);
            $action = match (true) {
                $history === [] => $this->action('order', 'get_orders'),
                count($history) === 1 && in_array($gap, $feedback, true) => $this->action('address', 'get_customer'),
                default => null,
            };
            return $this->plan(['decision' => $action ? 'tools' : 'answer', 'actions' => $action ? [$action] : []]);
        });
        $this->app->instance(AiManager::class, $ai);

        $work = fn () => app(AgentRunHandler::class)->handle($run->fresh());
        for ($i = 0; $i < 10 && ! $run->fresh()->isTerminal(); $i++) {
            if ($run->fresh()->sessionDeliveryStage() === 'active.1') {
                $reader = $run->replicate(['result_json', 'counters_json', 'started_at', 'completed_at']);
                $reader->forceFill(['run_id' => Str::uuid()->toString(), 'status' => AgentRun::STATUS_COMPLETED])->save();
                $this->assertSame('Aurora', data_get(app(AgentSessionEvidence::class)->load($reader, $this->context($reader)),
                    'api_tools.0.result.order.customer'));
                // A delayed timeout from the first collection cannot fail or repeat this round.
                (new ExecuteAgentRunJob($run->id, $run->tenant_id, sessionStage: 'active'))->failed(null);
                $this->assertFalse($run->fresh()->isTerminal());
            }
            $work();
        }
        $this->assertSame('partial', $run->fresh()->status);
        $this->assertStringContainsString($gap, $run->conversation->messages()->where('agent_run_id', $run->id)->sole()->content);
        $this->assertSame($depths, $run->toolExecutions()->orderBy('logical_index')->get()
            ->map(fn ($execution) => $execution->result_meta_json['dependency_depth'])->all());
    }

    public function test_missing_profile_blocks_research_before_planning_or_dispatching_tools(): void
    {
        $run = $this->makeRun();
        \App\Models\KbRetrievalProfile::where('tenant_id', 'acme')->delete();
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldNotReceive('chatWithHistory');
        $this->app->instance(AiManager::class, $ai);
        $executor = Mockery::mock(AgentWaveExecutor::class);
        $executor->shouldNotReceive('run');
        $this->app->instance(AgentWaveExecutor::class, $executor);

        $outcome = app(AgentLoop::class)->run($run, $this->context($run));

        $this->assertSame('retrieval_profile_required', $outcome->stopReason);
        $this->assertSame(0, $run->toolExecutions()->count());
        $answer = app(\App\Agent\AgentAnswerSynthesizer::class)->synthesize('Cerca documenti', $this->context($run), $outcome);
        $this->assertSame('retrieval_profile_required', $answer->grounding['reason']);
        $this->assertStringContainsString('configurazione del profilo aziendale', $answer->answer);
    }

    public function test_profile_gate_returned_by_worker_survives_reauthorization_and_redelivery_without_retry(): void
    {
        $run = $this->makeRun();
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->once()->andReturn($this->plan([
            'decision' => 'tools', 'actions' => [[
                'id' => 'kb', 'tool' => 'search_knowledge_base', 'arguments' => ['query' => 'Generazione issue'],
                'depends_on' => [], 'purpose' => 'Leggi documentazione',
            ]],
        ]));
        $this->app->instance(AiManager::class, $ai);
        $executor = Mockery::mock(AgentWaveExecutor::class);
        $executor->shouldReceive('run')->once()->andReturn([
            'kb' => new AgentToolActionResult(['error' => 'retrieval_profile_required'], 0, false, 'retrieval_profile_required'),
        ]);
        $this->app->instance(AgentWaveExecutor::class, $executor);

        foreach ([0, 1] as $attempt) {
            $outcome = app(AgentLoop::class)->run($run->fresh(), $this->context($run));
            $this->assertSame('retrieval_profile_required', $outcome->stopReason, 'Attempt '.$attempt);
        }
        $this->assertSame(1, $run->toolExecutions()->count());
        $completed = data_get($run->fresh()->result_json, 'completed_actions');
        $this->assertSame('retrieval_profile_required', $completed[0]['failure']['code']);
        $this->assertFalse($completed[0]['failure']['retryable']);
    }

    public static function dependencyDelays(): array
    {
        return ['immediate parent' => [0], 'parent leaves less than the planning estimate' => [27]];
    }

    #[DataProvider('dependencyDelays')]
    public function test_dependent_calls_persist_the_exact_parent_field_proof_before_dispatch_and_ground_the_child(int $delay): void
    {
        $this->freezeTime();
        config(['agent.job_timeout_seconds' => 120, 'agent.synthesis.time_reserve_seconds' => 60,
            'agent.planner.time_reserve_seconds' => 30, 'agent.waves.minimum_dispatch_seconds' => 5]);
        $this->route('get_orders'); $this->route('get_followup');
        ApiRoute::where('tenant_id', 'acme')->where('slug', 'get_orders')->firstOrFail()->update(['identity_fields' => ['reference']]);
        ApiRoute::where('tenant_id', 'acme')->where('slug', 'get_followup')->firstOrFail()->update(['identity_fields' => ['resource_key'],
            'tool_definition' => ['name' => 'get_followup', 'description' => 'Read resource',
                'input_schema' => ['type' => 'object', 'properties' => ['lookup' => ['type' => 'integer']]]]]);
        $run = $this->makeRun(); $phase = 0;
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->times(3)->andReturnUsing(function () use (&$phase, $delay) {
            if ($phase === 1 && $delay > 0) {
                $timeout = app(\App\Ai\AgentChatModelScope::class)->options([])['timeout'];
                $this->assertGreaterThanOrEqual(22, $timeout);
                $this->assertLessThanOrEqual(23, $timeout, 'Replanning must fit before the useful wave and synthesis reserves.');
            }
            return $this->plan(match ($phase++) {
                0 => ['decision' => 'tools', 'actions' => [$this->action('source', 'get_orders')]],
                1 => ['decision' => 'tools', 'actions' => [['id' => 'resource', 'tool' => 'get_followup',
                    'arguments' => ['lookup' => ['$from' => 'source', 'path' => 'resource_key']], 'depends_on' => ['source'], 'purpose' => 'Read resource']]],
                default => ['decision' => 'answer', 'actions' => []],
            });
        });
        $this->app->instance(AiManager::class, $ai);
        $executor = Mockery::mock(AgentWaveExecutor::class);
        $executor->shouldReceive('run')->twice()->andReturnUsing(function (array $tasks) use ($run, $delay) {
            $id = array_key_first($tasks);
            if ($id === 'source') {
                if ($delay > 0) $this->travel($delay)->seconds();
                return [$id => new AgentToolActionResult(['reference' => 'PURCHASE-Q91', 'resource_key' => 72345], 1)];
            }
            $execution = $run->toolExecutions()->where('tool_name', 'get_followup')->firstOrFail();
            $this->assertSame('resource_key', $execution->result_meta_json['argument_bindings'][0]['source_path']);
            $this->assertSame(['lookup' => 72345], $execution->arguments_json);
            return [$id => new AgentToolActionResult(['resource_key' => 72345, 'available' => 0], 1)];
        });
        $this->app->instance(AgentWaveExecutor::class, $executor);
        $outcome = app(AgentLoop::class)->run($run, $this->context($run));
        $this->assertSame('answer', $outcome->decision);
        $child = $outcome->evidence->apiTools()[1];
        $bound = app(\App\Services\Chat\Reasoning\EvidenceProjector::class)->bind($outcome->evidence->jsonSerialize(),
            ['tool_execution_id' => $child['execution_id'], 'evidence_hash' => $child['evidence_hash'], 'record_path' => '$'],
            ['PURCHASE-Q91'], 'acme', 'crm');
        $this->assertArrayNotHasKey('reason', $bound);
        $this->assertSame(0, $bound['record']['available']);
        $this->assertGreaterThanOrEqual(60, app(\App\Agent\AgentRunDeadline::class)->remaining($run));
    }

    public function test_completed_empty_knowledge_action_unblocks_dependency_after_replan(): void
    {
        $this->route('get_followup');
        $run = $this->makeRun();
        $phase = 0;
        $executor = Mockery::mock(AgentWaveExecutor::class);
        $executor->shouldReceive('run')->twice()->andReturnUsing(function (array $tasks) use (&$phase) {
            $this->assertCount(1, $tasks);
            $this->assertSame($phase === 0 ? 'kb' : 'followup', array_key_first($tasks));
            return [array_key_first($tasks) => $phase++ === 0
                ? new AgentToolActionResult(['documents' => []], 0)
                : new AgentToolActionResult(['result' => 'found'], 1)];
        });
        $this->app->instance(AgentWaveExecutor::class, $executor);
        $kb = ['id' => 'kb', 'tool' => 'search_knowledge_base', 'arguments' => ['query' => 'ordine'], 'depends_on' => [], 'purpose' => 'Search'];
        $dependent = $this->action('followup', 'get_followup', ['kb']);
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->times(3)->andReturn(
            $this->plan(['decision' => 'tools', 'actions' => [$kb, $dependent]]),
            $this->plan(['decision' => 'tools', 'actions' => [$dependent]]),
            $this->plan(['decision' => 'answer', 'actions' => []]));
        $this->app->instance(AiManager::class, $ai);
        $outcome = app(AgentLoop::class)->run($run, $this->context($run));
        $this->assertSame('answer', $outcome->decision, (string) $outcome->stopReason);
        $this->assertSame(['kb', 'followup'], array_column($outcome->completedActions, 'id'));
    }

    public function test_shared_physical_limit_waits_for_confirmation_after_allowed_sibling_is_merged(): void
    {
        config(['agent.limits.physical_hard' => 1]);
        $this->route('get_orders');
        $this->route('get_followup');
        $run = $this->makeRun();
        $executor = Mockery::mock(AgentWaveExecutor::class);
        $executor->shouldReceive('run')->once()->andReturnUsing(function (array $tasks) {
            $this->assertCount(1, $tasks);
            return [array_key_first($tasks) => new AgentToolActionResult(['order' => ['id' => 'ORDER-42']], 1)];
        });
        $this->app->instance(AgentWaveExecutor::class, $executor);
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->once()->andReturn($this->plan(['decision' => 'tools', 'actions' => [
            $this->action('orders', 'get_orders'), $this->action('followup', 'get_followup'),
        ]]));
        $this->app->instance(AiManager::class, $ai);
        $outcome = app(AgentLoop::class)->run($run, $this->context($run));
        $this->assertSame('awaiting_confirmation', $outcome->decision);
        $this->assertNotEmpty($outcome->evidence->apiTools());
        $this->assertSame(1, $run->fresh()->counters_json['physical_calls']);
        $this->assertNotEmpty(data_get($run->fresh()->budget_json, 'requested_extension'));
    }

    public function test_all_mcp_interactions_are_preserved_alongside_completed_siblings(): void
    {
        $this->route('get_orders');
        $this->mcpTool();
        $this->mcpTool('mcp_tracking_12345678');
        $run = $this->makeRun();
        $executor = Mockery::mock(AgentWaveExecutor::class);
        $executor->shouldReceive('run')->once()->andReturnUsing(function (array $tasks) {
            $this->assertCount(3, $tasks);
            return [
                'orders' => new AgentToolActionResult(['order' => ['id' => 'ORDER-42']], 1),
                'one' => new AgentToolActionResult(['error' => 'input_required'], 1, false, 'mcp_input_required', ['mcp' => ['pending_interaction_id' => 'interaction-one']]),
                'two' => new AgentToolActionResult(['error' => 'input_required'], 1, false, 'mcp_input_required', ['mcp' => ['pending_interaction_id' => 'interaction-two']]),
            ];
        });
        $this->app->instance(AgentWaveExecutor::class, $executor);
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->once()->andReturn($this->plan(['decision' => 'tools', 'actions' => [
            $this->action('orders', 'get_orders'), $this->action('one', 'mcp_shipments_12345678'),
            $this->action('two', 'mcp_tracking_12345678'),
        ]]));
        $this->app->instance(AiManager::class, $ai);
        $outcome = app(AgentLoop::class)->run($run, $this->context($run));
        $this->assertSame('awaiting_mcp_input', $outcome->decision);
        $this->assertCount(3, $outcome->completedActions);
        $this->assertNotEmpty($outcome->evidence->apiTools());
        $interactions = data_get($run->fresh()->result_json, 'pending_mcp_interaction.interactions');
        $this->assertCount(2, $interactions);
        $this->assertEqualsCanonicalizing(['interaction-one', 'interaction-two'], array_map(fn ($item) => data_get($item, 'interaction.pending_interaction_id'), $interactions));
    }

    public function test_interrupted_direct_call_is_accounted_without_being_reissued(): void
    {
        $this->route('get_orders');
        $run = $this->makeRun();
        $run->forceFill(['result_json' => [...$run->result_json, 'wave_dispatching' => true]])->save();
        $execution = $run->toolExecutions()->create(['logical_index' => 1, 'tool_name' => 'get_orders', 'tool_kind' => 'api',
            'status' => 'running', 'arguments_json' => [], 'started_at' => now(),
            'result_meta_json' => ['action_id' => 'original', 'wave_id' => 'interrupted', 'physical_quota' => 2,
                'arguments_hash' => hash('sha256', '[]')]]);
        $executor = Mockery::mock(AgentWaveExecutor::class);
        $executor->shouldNotReceive('run');
        $this->app->instance(AgentWaveExecutor::class, $executor);
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->once()->andReturn($this->plan([
            'decision' => 'tools', 'actions' => [$this->action('retry', 'get_orders')],
        ]));
        $this->app->instance(AiManager::class, $ai);
        $outcome = app(AgentLoop::class)->run($run, $this->context($run));
        $this->assertSame('partial', $outcome->decision);
        $this->assertSame('wave_interrupted', $execution->fresh()->error_code);
        $this->assertSame(2, $run->fresh()->counters_json['physical_calls']);
        $this->assertSame('duplicate_call_avoided', $outcome->completedActions[1]['error_code']);
        $this->assertFalse($run->fresh()->result_json['wave_dispatching']);
    }

    public function test_a_slow_plan_cannot_dispatch_a_wave_without_time_to_collect_it(): void
    {
        $this->freezeTime();
        $this->route('get_orders');
        $run = $this->makeRun();
        $executor = Mockery::mock(AgentWaveExecutor::class);
        $executor->shouldNotReceive('run');
        $this->app->instance(AgentWaveExecutor::class, $executor);
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->once()->andReturnUsing(function () {
            $this->travel(53)->seconds();
            return $this->plan(['decision' => 'tools', 'actions' => [$this->action('orders', 'get_orders')]]);
        });
        $this->app->instance(AiManager::class, $ai);

        $outcome = app(AgentLoop::class)->run($run, $this->context($run));

        $this->assertSame('partial', $outcome->decision);
        $this->assertSame('time_limit', $outcome->stopReason);
        $this->assertSame(0, $run->toolExecutions()->count());
        $this->assertSame(0, $run->fresh()->counters_json['logical_calls']);
        $this->assertSame(0, $run->fresh()->counters_json['physical_calls']);
        $this->assertEmpty(data_get($run->fresh()->result_json, 'waves', []));
    }

    public function test_first_research_can_use_a_bounded_plan_when_less_than_the_estimated_thirty_seconds_remain(): void
    {
        $this->freezeTime();
        config(['agent.job_timeout_seconds' => 120, 'agent.synthesis.time_reserve_seconds' => 60,
            'agent.planner.time_reserve_seconds' => 30, 'agent.waves.minimum_dispatch_seconds' => 5]);
        $this->route('get_orders');
        $run = $this->makeRun();
        $this->travel(23)->seconds();
        $executor = Mockery::mock(AgentWaveExecutor::class);
        $executor->shouldReceive('run')->once()->andReturnUsing(function (array $tasks) {
            $this->travel(2)->seconds();
            return [array_key_first($tasks) => new AgentToolActionResult(['order' => ['id' => 'ORDER-42']], 1)];
        });
        $this->app->instance(AgentWaveExecutor::class, $executor);
        $ai = Mockery::mock(AiManager::class);
        $planning = 0;
        $ai->shouldReceive('chatWithHistory')->twice()->andReturnUsing(function () use (&$planning) {
            $timeout = app(\App\Ai\AgentChatModelScope::class)->options([])['timeout'];
            if ($planning++ > 0) {
                $this->assertGreaterThanOrEqual(21, $timeout);
                $this->assertLessThanOrEqual(22, $timeout);
                return $this->plan(['decision' => 'answer', 'actions' => []]);
            }
            $this->assertGreaterThanOrEqual(26, $timeout);
            $this->assertLessThanOrEqual(27, $timeout, 'Milliseconds and HTTP seconds round down, never into the wave reserve.');
            $this->travel(3)->seconds();
            return $this->plan(['decision' => 'tools', 'actions' => [$this->action('orders', 'get_orders')]]);
        });
        $this->app->instance(AiManager::class, $ai);
        $outcome = app(AgentLoop::class)->run($run, $this->context($run));
        $this->assertSame('ORDER-42', data_get($outcome->evidence->apiTools(), '0.result.order.id'));
        $this->assertSame(1, $run->toolExecutions()->count());
        $this->assertSame('answer', $outcome->decision);
        $this->assertNull($outcome->stopReason);
        $this->assertGreaterThanOrEqual(60, app(\App\Agent\AgentRunDeadline::class)->remaining($run));
        $this->assertArrayNotHasKey('timeout', app(\App\Ai\AgentChatModelScope::class)->options([]));
    }

    public function test_first_research_still_stops_when_no_bounded_plan_and_useful_wave_fit(): void
    {
        $this->freezeTime();
        $run = $this->makeRun();
        $this->travel(47)->seconds();
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldNotReceive('chatWithHistory');
        $this->app->instance(AiManager::class, $ai);
        $outcome = app(AgentLoop::class)->run($run, $this->context($run));
        $this->assertSame('time_limit', $outcome->stopReason);
        $this->assertSame(0, $run->toolExecutions()->count());
    }

    public function test_a_first_plan_that_consumes_its_bounded_request_budget_returns_partial_instead_of_failing_the_worker(): void
    {
        $this->freezeTime();
        $run = $this->makeRun();
        $this->travel(23)->seconds();
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->once()->andReturnUsing(function () {
            $this->travel(26)->seconds();
            throw new \Illuminate\Http\Client\ConnectionException('Synthetic bounded request timeout');
        });
        $this->app->instance(AiManager::class, $ai);
        $outcome = app(AgentLoop::class)->run($run, $this->context($run));
        $this->assertSame('partial', $outcome->decision);
        $this->assertSame('time_limit', $outcome->stopReason);
        $this->assertSame(0, $run->toolExecutions()->count());
        $this->assertGreaterThanOrEqual(60, app(\App\Agent\AgentRunDeadline::class)->remaining($run));
    }

    public function test_collection_stops_before_a_plan_that_cannot_leave_a_useful_next_wave(): void
    {
        $this->freezeTime();
        $this->route('get_orders');
        $run = $this->makeRun();
        $executor = Mockery::mock(AgentWaveExecutor::class);
        $executor->shouldReceive('run')->once()->andReturnUsing(function (array $tasks) {
            $this->travel(47)->seconds();
            return [array_key_first($tasks) => new AgentToolActionResult(['order' => ['id' => 'ORDER-42']], 1)];
        });
        $this->app->instance(AgentWaveExecutor::class, $executor);
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->once()->andReturn($this->plan([
            'decision' => 'tools', 'actions' => [$this->action('orders', 'get_orders')],
        ]));
        $this->app->instance(AiManager::class, $ai);

        $outcome = app(AgentLoop::class)->run($run, $this->context($run));

        $this->assertSame('partial', $outcome->decision);
        $this->assertSame('time_limit', $outcome->stopReason);
        $this->assertSame('ORDER-42', data_get($outcome->evidence->apiTools(), '0.result.order.id'));
        $this->assertSame(1, $run->toolExecutions()->count());
        $this->assertSame(1, $run->fresh()->counters_json['logical_calls']);
        $this->assertSame(1, $run->fresh()->counters_json['physical_calls']);
    }

    public function test_a_replan_that_exhausts_its_bounded_budget_keeps_evidence_and_the_answer_reserve(): void
    {
        $this->freezeTime();
        $this->route('get_orders');
        $run = $this->makeRun();
        $executor = Mockery::mock(AgentWaveExecutor::class);
        $executor->shouldReceive('run')->once()->andReturnUsing(function (array $tasks) {
            $this->travel(27)->seconds();
            return [array_key_first($tasks) => new AgentToolActionResult(['order' => ['id' => 'ORDER-42']], 1)];
        });
        $this->app->instance(AgentWaveExecutor::class, $executor);
        $phase = 0;
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->twice()->andReturnUsing(function () use (&$phase) {
            if ($phase++ === 0) return $this->plan(['decision' => 'tools', 'actions' => [$this->action('orders', 'get_orders')]]);
            $this->assertLessThanOrEqual(23, app(\App\Ai\AgentChatModelScope::class)->options([])['timeout']);
            $this->travel(23)->seconds();
            throw new \Illuminate\Http\Client\ConnectionException('Synthetic bounded replan timeout');
        });
        $this->app->instance(AiManager::class, $ai);
        $outcome = app(AgentLoop::class)->run($run, $this->context($run));
        $this->assertSame('partial', $outcome->decision);
        $this->assertSame('time_limit', $outcome->stopReason);
        $this->assertSame('ORDER-42', data_get($outcome->evidence->apiTools(), '0.result.order.id'));
        $this->assertSame(1, $run->toolExecutions()->count());
        $this->assertGreaterThanOrEqual(60, app(\App\Agent\AgentRunDeadline::class)->remaining($run));
        $this->assertArrayNotHasKey('timeout', app(\App\Ai\AgentChatModelScope::class)->options([]));
    }

    private function action(string $id, string $tool, array $dependsOn = []): array
    {
        return ['id' => $id, 'tool' => $tool, 'arguments' => [], 'depends_on' => $dependsOn, 'purpose' => 'Read source'];
    }

    private function plan(array $payload): AiResponse
    {
        return new AiResponse(content: '', provider: 'fake', model: 'fake-agent',
            toolCalls: [['name' => 'submit_agent_plan', 'arguments' => $payload]]);
    }

    private function route(string $slug): void
    {
        $connector = ApiConnector::firstOrCreate(['tenant_id' => 'acme', 'project_key' => 'crm', 'name' => 'ERP'], ['is_active' => true]);
        ApiRoute::create(['tenant_id' => 'acme', 'api_connector_id' => $connector->id, 'project_key' => 'crm',
            'name' => $slug, 'slug' => $slug, 'http_method' => 'GET', 'url' => 'http://erp.example.test/'.$slug,
            'mode' => 'tool', 'status' => 'active', 'endpoint_type' => 'detail',
            'tool_definition' => ['name' => $slug, 'description' => $slug, 'input_schema' => ['type' => 'object', 'properties' => []]]]);
    }

    private function mcpTool(string $name = 'mcp_shipments_12345678'): void
    {
        config(['connector-mcp.enabled' => true, 'connector-mcp.runtime_mode' => 'active']);
        app(TenantContext::class)->set('acme');
        app(ConnectorTenantContext::class)->set('acme');
        $server = McpServerDefinition::create(['tenant_id' => 'acme', 'name' => $name, 'catalog_scope' => 'tenant',
            'transport' => 'auto', 'auth_mode' => 'none', 'endpoint' => 'https://mcp.example.test/mcp',
            'status' => McpServerDefinition::STATUS_ACTIVE]);
        $connection = McpConnection::create(['tenant_id' => 'acme', 'mcp_connector_server_id' => $server->id,
            'mode' => 'shared', 'label' => $name, 'project_key' => 'crm', 'status' => McpConnection::STATUS_ACTIVE]);
        McpConnectionTool::create(['tenant_id' => 'acme', 'mcp_connector_connection_id' => $connection->id,
            'remote_name' => 'shipments', 'local_name' => $name, 'description' => 'Read shipments',
            'input_schema_json' => ['type' => 'object', 'properties' => []],
            'annotations_json' => ['readOnlyHint' => true, 'idempotentHint' => true], 'risk' => 'read',
            'policy' => 'enabled', 'enabled' => true, 'confirmation_required' => false]);
    }

    private function makeRun(): AgentRun
    {
        \App\Models\KbRetrievalProfile::firstOrCreate(['tenant_id' => 'acme', 'project_key' => 'crm'],
            ['company_context' => 'Customer orders and shipping operations.']);
        $user = User::create(['name' => 'Wave tester', 'email' => 'wave@example.test', 'password' => 'password']);
        $conversation = Conversation::create(['tenant_id' => 'acme', 'user_id' => $user->id, 'project_key' => 'crm']);
        return AgentRun::create(['run_id' => Str::uuid()->toString(), 'tenant_id' => 'acme', 'project_key' => 'crm',
            'channel' => 'chat', 'actor_type' => 'user', 'actor_id' => (string) $user->id, 'user_id' => $user->id, 'conversation_id' => $conversation->id, 'locale' => 'it-IT', 'timezone' => 'Europe/Rome',
            'status' => AgentRun::STATUS_RUNNING, 'input_json' => ['question' => 'Controlla ordine e spedizione'],
            'budget_json' => [], 'counters_json' => [], 'started_at' => now(),
            'result_json' => ['question_understanding' => ['available' => true, 'language' => 'it', 'intent' => 'Controlla ordine e spedizione',
                'action' => 'research', 'kb_queries' => [], 'mentions' => [], 'references_previous_turn' => false,
                'context_mode' => 'new', 'requires_research' => true,
                'subquestions' => [
                    ['question' => 'Controlla ordine', 'topic' => 'ordine', 'identifiers' => [], 'aspect' => 'status', 'fields' => []],
                    ['question' => 'Controlla spedizione', 'topic' => 'spedizione', 'identifiers' => [], 'aspect' => 'status', 'fields' => []],
                ]]]]);
    }

    private function context(AgentRun $run): AgentExecutionContext
    {
        return AgentExecutionContext::fromArray($run->toArray());
    }
}
