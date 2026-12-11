<?php

declare(strict_types=1);

namespace Tests\Feature\Agent;

use App\Agent\AgentContextGenerator;
use App\Agent\AgentExecutionContext;
use App\Agent\AgentProgressiveOrders;
use App\Agent\Waves\AgentWaveExecutor;
use App\Ai\AiManager;
use App\Ai\AiResponse;
use App\Http\Controllers\Api\AgentMessageController;
use App\Http\Controllers\Api\AgentRunControlController;
use App\Http\Controllers\Api\AgentRunEventController;
use App\Http\Controllers\Api\MessageController;
use App\Jobs\ExecuteAgentRunJob;
use App\Models\AgentDiagnosticSpan;
use App\Models\AgentRun;
use App\Models\Conversation;
use App\Models\KbRetrievalProfile;
use App\Models\KnowledgeDocument;
use App\Models\ProjectMembership;
use App\Models\User;
use App\Services\Kb\Chat\ChatRetrievalService;
use App\Services\Kb\Retrieval\SearchResult;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Mockery;
use Padosoft\AskMyDocsConnectorApi\Models\ApiConnector;
use Padosoft\AskMyDocsConnectorApi\Models\ApiRoute;
use Padosoft\AskMyDocsConnectorBase\Support\TenantContext as PackageTenant;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class AgentProgressiveOrdersTest extends TestCase
{
    use RefreshDatabase;

    private const QUESTION = 'What is the status of orders A-101, B-102 and C-103?';

    protected function defineRoutes($router): void
    {
        Route::middleware(['api', 'auth'])->group(function (): void {
            Route::post('/conversations/{conversation}/messages/agent', [AgentMessageController::class, 'store']);
            Route::get('/conversations/{conversation}/messages', [MessageController::class, 'index']);
            Route::get('/agent-runs/{run}/events', AgentRunEventController::class);
            Route::post('/agent-runs/{run}/cancel', [AgentRunControlController::class, 'cancel']);
        });
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_web_turn_adopts_each_source_and_replays_authorized_cards(bool $concurrent): void
    {
        [$user, $conversation, $route] = $this->fixture($concurrent);
        $email = $this->email('Yesterday’s update', "Order A-101: Pending\n> Order B-102: Shipped");
        $ambiguous = $this->email('Orders A-101 and C-103', "Order X-910: Shipped\nC-103 was discussed.\nOrder C-103: Pending\nOrder C-103: Shipped");
        $run = $this->startTurn($conversation);
        $first = null;
        $firstMs = null;
        $calls = [];
        $searches = 0;
        $start = hrtime(true);
        $retrieval = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $retrieval->shouldReceive('retrieve')->once()->andReturnUsing(function () use ($run, &$first, &$firstMs, &$searches, $start) {
            $searches++;
            $response = $this->poll($run)->assertOk()->assertJsonPath('status', 'running');
            $first = collect($response->json('events'))->first(fn ($event) => data_get($event, 'data.order_lookup.verified') === 1);
            $firstMs = (hrtime(true) - $start) / 1e6;
            // HTTP read while the shared KB tool is still inside retrieval.
            $this->assertSame('Shipped', data_get($first, 'data.order_lookup.orders.0.current.status'));
            $this->assertSame([], data_get($first, 'data.order_lookup.orders.0.emails'));
            $this->assertNull(data_get($first, 'data.order_lookup.orders.1.current'));
            $this->assertFalse(collect($response->json('events'))->contains('type', 'run.partial'));
            usleep(30000);

            return new SearchResult(collect(), collect(), collect());
        });
        $this->app->instance(ChatRetrievalService::class, $retrieval);
        Http::fake(function ($request) use (&$calls) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $id = $query['id'] ?? '';
            $calls[] = $id;
            if ($id === 'B-102') {
                usleep(60000);
            }
            if ($id === 'C-103') {
                return Http::response(['error' => 'fixture_error', 'private' => 'provider_private_value'], 503);
            }

            return Http::response(['order_code' => $id,
                'order_status' => $id === 'A-101' ? 'Shipped' : 'Pending', 'private' => 'provider_private_value']);
        });
        $this->deliver($run, $user);
        $finalMs = (hrtime(true) - $start) / 1e6;

        $this->assertLessThan($finalMs, $firstMs);
        $replay = $this->poll($run, $first['sequence'])->assertOk()->assertJsonPath('status', 'partial');
        $events = collect($replay->json('events'));
        $this->assertNotContains($first['sequence'], $events->pluck('sequence'));
        $updated = $events->first(fn ($event) => data_get($event, 'data.order_lookup.orders.0.emails.0') !== null);
        $this->assertSame('Shipped', data_get($updated, 'data.order_lookup.orders.0.current.status'));
        $this->assertSame('Order A-101: Pending', data_get($updated, 'data.order_lookup.orders.0.emails.0.quote'));
        $this->assertSame('2026-10-12T10:00:00+00:00', data_get($updated, 'data.order_lookup.orders.0.emails.0.date'));
        $this->assertTrue(data_get($updated, 'data.order_lookup.orders.0.different_statuses'));
        $this->assertCount(1, $events->whereIn('type', ['run.completed', 'run.partial']));
        $replay->assertJsonPath('events.'.($events->count() - 1).'.data.order_lookup.verified', 2);
        $final = $events->last();
        $this->poll($run, $final['sequence'])->assertOk()->assertJsonCount(0, 'events');
        $this->assertSame(['verified', 'verified', 'failed'], array_column($final['data']['order_lookup']['orders'], 'outcome'));
        $this->assertSame([], data_get($final, 'data.order_lookup.orders.1.emails'));
        $this->assertSame([], data_get($final, 'data.order_lookup.orders.2.emails'));
        $this->assertSame(['A-101', 'B-102', 'C-103', 'C-103'], $calls);
        $this->assertSame(1, $searches);
        $this->assertStringNotContainsString('provider_private_value', $replay->getContent());
        $this->assertSame(4, $run->counters_json['logical_calls']);
        $this->assertSame(count($calls), $run->counters_json['physical_calls']);
        $this->assertSame(1, $run->counters_json['iterations']);

        $sse = $this->get("/agent-runs/$run->run_id/events", ['Last-Event-ID' => (string) $first['sequence']])->assertOk()->streamedContent();
        $this->assertStringContainsString('event: research.orders', $sse);
        $this->assertStringContainsString('Order A-101: Pending', $sse);
        $this->assertStringContainsString('event: run.partial', $sse);
        $this->assertStringNotContainsString("id: {$first['sequence']}\n", $sse);

        $history = "/conversations/$conversation->id/messages";
        $this->getJson($history)->assertOk()->assertJsonCount(2)->assertSee('Order A-101: Pending')->assertDontSee('provider_private_value');
        $this->deliverOnce($run, $user);
        $this->assertSame(1, $run->events()->where('type', 'run.partial')->count());
        $this->assertSame(4, $run->toolExecutions()->count());

        $email->update(['source_acl_enforced_at' => now()]);
        $ambiguous->update(['status' => 'archived']);
        $route->update(['status' => 'draft']);
        $revoked = $this->poll($run)->assertOk()->assertDontSee('Order A-101: Pending')->assertDontSee('Shipped');
        $this->assertSame(0, data_get(collect($revoked->json('events'))->last(), 'data.order_lookup.verified'));
        $this->getJson($history)->assertOk()->assertDontSee('Order A-101: Pending')->assertDontSee('Shipped');

        $another = User::create(['name' => 'Another', 'email' => 'order-other@example.test', 'password' => 'password']);
        $this->actingAs($another);
        $this->poll($run)->assertNotFound();
        $this->actingAs($user);
        app(TenantContext::class)->set('another-tenant');
        $this->poll($run)->assertNotFound();

        if (getenv('ORDER_FIXTURE_TIMING')) {
            fwrite(STDERR, sprintf("\nConcurrent session=%s: poll first %.1f ms, worker final %.1f ms, API %d, KB %d, provider 0.\n",
                $concurrent ? 'on' : 'off', $firstMs, $finalMs, count($calls), $searches));
            $this->printSpans($run);
        }
    }

    public function test_cancel_keeps_the_adopted_card_and_discards_late_results(): void
    {
        [$user, $conversation] = $this->fixture(false);
        $run = $this->startTurn($conversation);
        $retrieval = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $retrieval->shouldReceive('retrieve')->once()->andReturnUsing(function () use ($run) {
            $this->postJson("/agent-runs/$run->run_id/cancel")->assertOk();

            return new SearchResult(collect(), collect(), collect());
        });
        $this->app->instance(ChatRetrievalService::class, $retrieval);
        Http::fake(['93.184.216.34/*' => Http::response(['order_code' => 'A-101', 'order_status' => 'Shipped'])]);
        $this->deliver($run, $user);

        $events = collect($this->poll($run)->assertOk()->assertJsonPath('status', 'cancelled')->json('events'));
        $this->assertSame('run.cancelled', $events->last()['type']);
        $this->assertSame(1, data_get($events->last(), 'data.order_lookup.verified'));
        $this->assertCount(2, $events->where('type', AgentProgressiveOrders::EVENT));
        $this->assertSame(1, $run->counters_json['physical_calls']);
        $this->assertSame(0, $conversation->messages()->where('role', 'assistant')->count());
        $this->deliverOnce($run, $user);
        $this->assertSame($events->last()['sequence'], $run->last_sequence);
    }

    #[TestWith([false, true])]
    #[TestWith([true, true])]
    #[TestWith([false, false])]
    #[TestWith([false, true, true])]
    public function test_standard_wave_publishes_the_first_order_while_the_knowledge_base_is_running(bool $wrongRecord, bool $publishResearch, bool $review = false): void
    {
        [$user, $conversation] = $this->fixture(false);
        config(['agent.progressive.review.enabled' => $review, 'agent.progressive.research_results' => $publishResearch, 'agent.progressive_orders.enabled' => false, 'agent.waves.combined_initial_planning' => false,
            'agent.planner.mode' => 'classic', 'kb.investigation.enabled' => true, 'reasoning.enabled' => true]);
        $this->email('Yesterday’s update', "Order A-101: Pending\n> Order B-102: Shipped");
        $this->email('Orders A-101 and C-103', "Order X-910: Shipped\nC-103 was discussed.\nOrder C-103: Pending\nOrder C-103: Shipped");
        $run = $this->startTurn($conversation);
        $ids = ['A-101', 'B-102', 'C-103'];
        $tasks = ['topic' => 'orders', 'identifiers' => $ids, 'aspect' => 'status', 'fields' => ['status'],
            'deliverable' => ['kind' => 'answer', 'quantity' => null, 'freshness' => 'current']];
        $calls = $provider = $reviewedKinds = [];
        $summaryCalls = 0;
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithProvider')->andReturnUsing(function () use ($tasks, $ids, &$provider) {
            $provider[] = 'interpretation';

            return new AiResponse(json_encode(['language' => 'en', 'intent' => self::QUESTION, 'action' => 'research',
                'kb_queries' => [self::QUESTION], 'mentions' => array_map(fn ($id) => ['text' => $id, 'type' => 'identifier'], $ids),
                'references_previous_turn' => false, 'focus' => array_diff_key($tasks, ['deliverable' => true]), 'subquestions' => [$tasks + ['question' => self::QUESTION,
                    'kb_queries' => [self::QUESTION], 'context_mode' => 'new', 'requires_research' => true]],
                'context_mode' => 'new', 'requires_research' => true, 'requires_composition' => false,
                'follow_up_target' => 'sources', 'deliverable' => $tasks['deliverable'], 'transition' => 'new',
                'resolved_references' => [], 'needs_clarification' => false, 'clarification' => '']), 'fixture', 'fixture');
        });
        $ai->shouldReceive('chatWithHistory')->andReturnUsing(function ($system, $messages, $options) use ($ids, &$provider, &$calls, &$summaryCalls) {
            if (($options['response_format']['type'] ?? null) === 'json_object') {
                $summaryCalls++;
                return new AiResponse('{"summaries":[{"index":0,"text":"The order has a recorded status."}]}', 'fixture', 'quick-fixture');
            }
            $name = data_get($options, 'tool_choice.function.name');
            $provider[] = $name;
            if ($name === 'submit_agent_plan') {
                $actions = array_map(fn ($id) => ['id' => strtolower($id), 'tool' => 'get_order', 'arguments' => ['id' => $id],
                    'depends_on' => [], 'purpose' => 'Read current status'], $ids);
                array_splice($actions, 1, 0, [['id' => 'email', 'tool' => 'search_knowledge_base', 'arguments' => ['query' => self::QUESTION],
                    'depends_on' => [], 'purpose' => 'Read correspondence']]);
                $result = $calls === [] ? ['decision' => 'tools', 'actions' => $actions] : ['decision' => 'answer', 'actions' => []];
            } else {
                $result = ['completeness' => 'insufficient', 'claims' => [], 'limitations' => ['Fixture synthesis'],
                    'requires_selection' => false, 'render_table' => false];
            }

            return new AiResponse('', 'fixture', 'fixture', toolCalls: [['name' => $name, 'arguments' => $result]]);
        });
        $this->app->instance(AiManager::class, $ai);
        $duringLookup = [];
        $firstObserved = null;
        $start = hrtime(true);
        $retrieval = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $retrieval->shouldReceive('retrieve')->once()->andReturnUsing(function () use ($run, &$duringLookup, &$start, &$firstObserved) {
            $duringLookup = $this->poll($run)->json('events');
            $firstObserved = (hrtime(true) - $start) / 1e6;
            usleep(30000);

            return new SearchResult(collect(), collect(), collect());
        });
        $this->app->instance(ChatRetrievalService::class, $retrieval);
        Http::fake(function ($request) use (&$calls, $wrongRecord, &$reviewedKinds) {
            if (str_contains($request->url(), 'openrouter.ai/api/alpha/decisions')) {
                $reviewedKinds[] = array_column($request['state']['candidates'], 'kind');
                $answers = [];
                foreach ($request['questions'] as $key => $question) $answers[$key] = ['type' => 'noul', 'noul' => .99];
                return Http::response(['id' => 'review-fixture', 'model' => 'quick-decision', 'answers' => $answers]);
            }
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $id = $query['id'] ?? '';
            $calls[] = $id;
            if ($id === 'B-102') {
                usleep(60000);
            }
            if ($id === 'C-103') {
                return Http::response(['error' => 'fixture_error', 'private' => 'provider_private_value'], 503);
            }

            return Http::response(['order_code' => $wrongRecord && $id === 'B-102' ? 'WRONG-999' : $id,
                'order_status' => $id === 'A-101' ? 'Shipped' : 'Pending', 'private' => 'provider_private_value']);
        });
        $start = hrtime(true);
        $this->deliver($run, $user);
        $this->assertArrayNotHasKey(AgentProgressiveOrders::STATE, $run->result_json);
        $this->assertSame(['A-101', 'B-102', 'C-103', 'C-103'], $calls);
        $this->assertSame(1, $run->toolExecutions()->where('tool_name', 'search_knowledge_base')->where('status', 'completed')->count());
        if ($review) {
            $this->assertContains('record', array_merge(...$reviewedKinds));
            $this->assertContains('document', array_merge(...$reviewedKinds));
            $this->assertCount(3, $reviewedKinds);
            $this->assertSame(3, $summaryCalls);
        }
        $this->assertSame(['interpretation', 'submit_agent_plan', 'submit_agent_plan', 'submit_agent_answer'], $provider);
        $this->poll($run)->assertOk()->assertDontSee('research.orders')->assertDontSee('WRONG-999');
        $this->assertNotNull($firstObserved);
        if ($publishResearch) {
            $firstResult = collect($duringLookup)->where('type', 'research.result')->sole();
            $this->assertSame(['order_code' => 'A-101', 'order_status' => 'Shipped'], $firstResult['data']['records'][0]);
            $this->assertArrayNotHasKey('private', $firstResult['data']['records'][0]);
            if ($review) $this->assertSame(['The order has a recorded status.'], $firstResult['data']['summaries']);
        } else {
            $this->assertEmpty(collect($duringLookup)->where('type', 'research.result'));
            $this->assertSame(0, $conversation->messages()->where('metadata->session_interim', true)->count());
        }
        $this->assertNotNull($conversation->messages()->where('agent_run_id', $run->id)->sole());
        if (getenv('ORDER_FIXTURE_TIMING') && $publishResearch) {
            fwrite(STDERR, sprintf("\nStandard wave: first order observed by %.1f ms, worker final %.1f ms, API %d, KB 1, provider %d.\n",
                $firstObserved, (hrtime(true) - $start) / 1e6, count($calls), count($provider)));
            fwrite(STDERR, sprintf("Progressive review: %d summary, %d decision calls.\n", $summaryCalls, count($reviewedKinds)));
            $this->printSpans($run);
        }
    }

    public function test_fast_review_independently_accepts_relevant_sources_and_rejects_unsupported_summaries(): void
    {
        [$user, $conversation] = $this->fixture(false);
        $run = $this->startTurn($conversation);
        $execution = $run->toolExecutions()->create(['logical_index' => 1, 'tool_name' => 'search_knowledge_base',
            'tool_kind' => 'knowledge', 'status' => 'completed', 'completed_at' => now()]);
        config(['agent.progressive.review.max_results' => 1]);
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->once()->andReturn(new AiResponse(json_encode(['summaries' => [
            ['index' => 0, 'text' => 'The client confirmed receipt.'],
            ['index' => 1, 'text' => 'Refund paid in full.'],
            ['index' => 2, 'text' => 'Order B is shipped.'],
        ]]), 'fake', 'fast-fake'));
        $this->app->instance(AiManager::class, $ai);
        Http::preventStrayRequests();
        Http::fake(['https://openrouter.ai/api/alpha/decisions' => function ($request) {
            $this->assertSame(['relevant_0', 'summary_0', 'relevant_1', 'summary_1', 'relevant_2', 'summary_2'],
                array_keys($request['questions']));
            $answers = [];
            foreach ($request['questions'] as $key => $_) {
                $answers[$key] = ['type' => 'noul', 'noul' => match ($key) {
                    'relevant_1' => .01, 'summary_2' => .50, default => .99,
                }];
            }
            return Http::response(['id' => 'test', 'model' => 'fake-jev', 'answers' => $answers]);
        }]);
        $candidates = [
            ['kind' => 'document', 'passage' => 'The client confirmed receipt.'],
            ['kind' => 'document', 'passage' => 'Unrelated weather report.'],
            ['kind' => 'record', 'record' => ['id' => 'B-102', 'status' => 'Pending']],
        ];
        $review = app(\App\Agent\AgentResearchReview::class);
        $this->assertSame([0 => 'The client confirmed receipt.', 2 => null], $review->assess($run, $execution, $candidates));
        $this->assertSame([], $review->assess($run, $execution, $candidates));
        $sibling = $run->toolExecutions()->create(['logical_index' => 2, 'tool_name' => 'get_order',
            'tool_kind' => 'api', 'status' => 'completed', 'completed_at' => now()]);
        $this->assertSame([], $review->assess($run, $sibling, $candidates));
        Http::assertSentCount(1);
    }

    public function test_fast_review_with_failed_decision_never_releases_proposed_text(): void
    {
        [$user, $conversation] = $this->fixture(false);
        $run = $this->startTurn($conversation);
        $execution = $run->toolExecutions()->create(['logical_index' => 1, 'tool_name' => 'get_order',
            'tool_kind' => 'api', 'status' => 'completed', 'completed_at' => now()]);
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->once()->andReturn(new AiResponse(
            '{"summaries":[{"index":0,"text":"Unsupported refund."}]}', 'fake', 'fast-fake'));
        $this->app->instance(AiManager::class, $ai);
        Http::preventStrayRequests();
        Http::fake(['https://openrouter.ai/api/alpha/decisions' => Http::response([], 503)]);
        $review = app(\App\Agent\AgentResearchReview::class);
        $this->assertSame([], $review->assess($run, $execution, [['kind' => 'record', 'record' => ['id' => 'A-101']]]));
        Http::assertSentCount(1);
    }

    public function test_overlapping_kb_results_reuse_only_identical_citations_and_keep_new_sources(): void
    {
        [$user, $conversation] = $this->fixture(false);
        config(['agent.progressive_orders.enabled' => false, 'agent.progressive.review.enabled' => false]);
        $run = $this->startTurn($conversation);
        $first = $this->email('First email', 'Order A-101 was shipped.');
        $second = $this->email('Second email', 'Order B-102 is pending.');
        $candidate = fn ($document) => ['document' => $document->toArray(),
            'chunk_id' => $document->chunks()->first()->id, 'chunk_text' => $document->chunks()->first()->chunk_text,
            'chunk_hash' => $document->chunks()->first()->chunk_hash];
        $envelope = app(\App\Agent\Evidence\AgentEvidenceFactory::class)->fromSearchResult(
            new SearchResult(collect([$candidate($first), $candidate($second)]), collect(), collect()));
        $documents = $envelope->documents();
        $publisher = app(\App\Agent\AgentResearchResults::class);
        foreach ([[$documents[0]], $documents] as $index => $found) {
            $execution = $run->toolExecutions()->create(['logical_index' => $index + 1, 'tool_name' => 'search_knowledge_base',
                'tool_kind' => 'knowledge', 'status' => 'completed', 'completed_at' => now()]);
            $publisher->publish($run, $execution, $envelope, ['documents' => $found]);
        }
        $events = $run->events()->where('type', 'research.result')->orderBy('sequence')->get();
        $this->assertCount(2, $events);
        $this->assertSame([$first->id], array_column(data_get($events[0]->payload_json, 'data.citations'), 'document_id'));
        $this->assertSame([$second->id], array_column(data_get($events[1]->payload_json, 'data.citations'), 'document_id'));
    }

    public function test_worker_redelivery_keeps_an_adopted_execution_and_does_not_repeat_the_open_wave(): void
    {
        [$user, $conversation] = $this->fixture(true);
        $run = $this->startTurn($conversation);
        $this->deliverOnce($run, $user);
        $this->deliverOnce($run, $user);
        $this->assertSame('active', $run->sessionStage());
        Http::fake(['93.184.216.34/*' => Http::response(['order_code' => 'A-101', 'order_status' => 'Shipped'])]);
        $this->app->instance(AgentWaveExecutor::class, new class extends AgentWaveExecutor {
            public function run(array $tasks, bool $forceProcess = false, ?\Closure $diagnostics = null, ?float $timeoutSeconds = null,
                ?\Closure $onResult = null): array
            {
                parent::run(array_slice($tasks, 0, 1, true), $forceProcess, $diagnostics, $timeoutSeconds, $onResult);
                throw new \RuntimeException('fixture parent interrupted');
            }
        });
        try {
            // Stop the collection entry point before the handler's exception
            // handling, as if the owning PHP process died after committing A.
            app(AgentContextGenerator::class)->generate($run, AgentExecutionContext::fromRun($run), null);
            $this->fail('The fixture did not interrupt the wave.');
        } catch (\RuntimeException $error) {
            $this->assertSame('fixture parent interrupted', $error->getMessage());
        } finally {
            $this->app->forgetInstance(AgentWaveExecutor::class);
        }
        $run->refresh();
        $this->assertTrue($run->result_json['wave_dispatching']);
        $checkpoint = collect($this->poll($run)->assertOk()->json('events'))->last()['data']['order_lookup'];
        $this->assertSame(1, $checkpoint['verified']);
        $executionId = $checkpoint['orders'][0]['current']['execution_id'];
        $this->deliver($run, $user);

        $this->assertSame('partial', $run->status);
        Http::assertSentCount(1);
        $this->assertSame(4, $run->toolExecutions()->count());
        $this->assertSame(2, $run->events()->where('type', AgentProgressiveOrders::EVENT)->count());
        $final = collect($this->poll($run)->assertOk()->json('events'))->last()['data']['order_lookup'];
        $this->assertSame($executionId, $final['orders'][0]['current']['execution_id']);
        $this->assertSame(['verified', 'failed', 'failed'], array_column($final['orders'], 'outcome'));
        $this->assertSame($run->toolExecutions()->sum('physical_request_count'), $run->counters_json['physical_calls']);
    }

    private function fixture(bool $concurrent): array
    {
        Queue::fake();
        Http::preventStrayRequests();
        app(TenantContext::class)->set('order-fixture');
        app(PackageTenant::class)->set('order-fixture');
        config(['agent.waves.enabled' => true, 'agent.concurrent_session' => $concurrent, 'agent.verify_session_workers' => false,
            'agent.waves.process_concurrency' => 3, 'agent.two_call_search.enabled' => false, 'agent.progressive_orders.enabled' => true,
            'connector-api.defaults.retry_times' => 1, 'connector-api.ssrf.resolve_dns' => false]);
        $this->app->instance(AiManager::class, Mockery::mock(AiManager::class));
        $user = User::create(['name' => 'Operator', 'email' => 'order-user@example.test', 'password' => 'password']);
        $this->actingAs($user);
        ProjectMembership::create(['tenant_id' => 'order-fixture', 'project_key' => 'orders', 'user_id' => $user->id, 'role' => 'member']);
        $conversation = Conversation::create(['tenant_id' => 'order-fixture', 'user_id' => $user->id, 'project_key' => 'orders']);
        KbRetrievalProfile::create(['tenant_id' => 'order-fixture', 'project_key' => 'orders', 'company_context' => 'Order fulfillment']);
        $connector = ApiConnector::create(['tenant_id' => 'order-fixture', 'project_key' => 'orders', 'name' => 'ERP', 'is_active' => true]);
        $route = ApiRoute::create(['tenant_id' => 'order-fixture', 'project_key' => 'orders', 'api_connector_id' => $connector->id,
            'name' => 'ERP orders', 'slug' => 'get_order', 'http_method' => 'GET', 'url' => 'https://93.184.216.34/orders',
            'mode' => 'tool', 'status' => 'active', 'endpoint_type' => 'detail', 'identity_fields' => ['order_code'],
            'tool_definition' => ['name' => 'get_order', 'description' => 'Read the status for one order.',
                'input_schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'pattern' => '^[A-Z]-[0-9]{3}$']],
                    'required' => ['id']]]]);
        $route->parameters()->create(['tenant_id' => 'order-fixture', 'name' => 'id', 'location' => 'query',
            'source' => 'llm', 'type' => 'string', 'required' => true, 'sort_order' => 0]);
        config(['agent.progressive_orders.contract' => ['tenant' => 'order-fixture', 'project' => 'orders', 'route_id' => $route->id,
            'input' => 'id', 'identity' => 'order_code', 'status' => 'order_status', 'statuses' => ['Pending', 'Shipped']]]);

        return [$user, $conversation, $route];
    }

    private function email(string $title, string $text): KnowledgeDocument
    {
        $hash = hash('sha256', $text);
        $document = KnowledgeDocument::create(['tenant_id' => 'order-fixture', 'project_key' => 'orders', 'source_type' => 'text',
            'title' => $title, 'source_path' => str($title)->slug().'.txt', 'status' => 'active', 'document_hash' => $hash, 'version_hash' => $hash,
            'metadata' => ['connector' => 'imap', 'imap_doc_key' => $hash, 'imap' => ['date' => '2026-10-12T10:00:00+00:00']]]);
        $document->chunks()->create(['tenant_id' => 'order-fixture', 'project_key' => 'orders', 'chunk_order' => 0,
            'chunk_text' => $text, 'chunk_hash' => $hash]);

        return $document;
    }

    private function startTurn(Conversation $conversation): AgentRun
    {
        $response = $this->postJson("/conversations/$conversation->id/messages/agent", ['content' => self::QUESTION])->assertAccepted();

        return AgentRun::query()->where('run_id', $response->json('run_id'))->sole();
    }

    private function poll(AgentRun $run, int $after = 0): TestResponse
    {
        return $this->getJson("/agent-runs/$run->run_id/events?transport=poll&after=$after");
    }

    private function deliver(AgentRun $run, User $user): void
    {
        for ($delivery = 0; $delivery < 8 && ! $run->isTerminal(); $delivery++) {
            $this->deliverOnce($run, $user);
        }
        $this->assertTrue($run->isTerminal(), json_encode([$run->status, $run->error_code, $run->result_json]));
    }

    private function deliverOnce(AgentRun $run, User $user): void
    {
        $job = Queue::pushed(ExecuteAgentRunJob::class, fn (ExecuteAgentRunJob $queued) =>
            $queued->agentRunId === $run->id && $queued->sessionStage === $run->sessionDeliveryStage())->last()
            ?? new ExecuteAgentRunJob($run->id, $run->tenant_id, sessionStage: $run->sessionDeliveryStage());
        app()->call([$job, 'handle']);
        $this->actingAs($user);
        app(TenantContext::class)->set('order-fixture');
        app(PackageTenant::class)->set('order-fixture');
        $run->refresh();
    }

    private function printSpans(AgentRun $run): void
    {
        $durations = AgentDiagnosticSpan::query()->forTenant($run->tenant_id)->where('agent_run_id', $run->id)
            ->whereIn('phase', ['queue.wait', 'orders.route', 'question.interpretation', 'planner.decide', 'kb.exact_lookup', 'kb.embedding',
                'tool.execute', 'orders.verify_observation', 'synthesis.execute', 'provider.synthesis'])->get()
            ->groupBy('phase')->map(fn ($spans) => $spans->pluck('duration_ms'));
        fwrite(STDERR, 'Diagnostic spans in ms '.json_encode($durations, JSON_THROW_ON_ERROR)."\n");
    }
}
