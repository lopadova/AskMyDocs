<?php

declare(strict_types=1);

namespace Tests\Feature\Pact;

use App\Agent\AgentExecutionContext;
use App\Agent\AgentEventPublisher;
use App\Agent\AgentSessionWorkers;
use App\Agent\Budget\AgentBudgetTracker;
use App\Agent\Evidence\AgentEvidenceFactory;
use App\Agent\Tools\AgentServerToolRunner;
use App\Agent\Tools\AgentToolRegistry;
use App\Ai\AiManager;
use App\Ai\AiResponse;
use App\Http\Middleware\AuthorizeTenantHeader;
use App\Jobs\ExecuteAgentRunJob;
use App\Models\AgentRun;
use App\Models\KnowledgeDocument;
use App\Models\Message;
use App\Models\ProjectMembership;
use App\Models\User;
use App\Pact\Native\ChatHandler;
use App\Pact\Native\ClientServiceProvider;
use App\Pact\Native\ConsentScope;
use App\Pact\Native\PendingConsent;
use App\Pact\Native\ResearchUpdates;
use App\Pact\Native\Subject;
use App\Pact\Native\SubjectResolver;
use App\Pact\Native\TaskAccess;
use App\Services\Kb\Chat\ChatRetrievalService;
use App\Services\Kb\Retrieval\SearchResult;
use App\Support\TenantContext;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\Worker as QueueWorker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\ResourceServer;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use Mockery;
use Pact\Pact;
use Pact\PactError;
use PactLaravel\Execution\AgentContext;
use PactLaravel\Models\Connection;
use PactLaravel\Models\Member;
use PactLaravel\Models\OAuthClient;
use PactLaravel\Models\Task;
use PactLaravel\PactServiceProvider;
use PactLaravel\Runtime\ExecuteTaskJob;
use PactLaravel\Runtime\Routes as PactRoutes;
use PactLaravel\Runtime\TaskService;
use PactLaravel\Runtime\Worker;
use PHPUnit\Framework\Attributes\DataProvider;
use Padosoft\AskMyDocsConnectorApi\Models\ApiConnector;
use Padosoft\AskMyDocsConnectorApi\Models\ApiRoute;
use Psr\Http\Message\ServerRequestInterface;
use Tests\TestCase;

final class NativeClientTest extends TestCase
{
    use RefreshDatabase;

    private QueueManager $queueManager;

    protected function setUp(): void
    {
        parent::setUp();
        $root = dirname(__DIR__, 3);
        $sdk = $root.'/vendor/pact-protocol/laravel';
        foreach (glob($sdk.'/database/migrations/*.php') as $path) {
            (require $path)->up();
        }
        (require $root.'/database/migrations/2026_11_21_000001_create_pact_client_subjects.php')->up();
        (require $root.'/database/migrations/2026_11_23_000001_create_pact_client_consents.php')->up();
        config([
            'pact.enabled' => true,
            'pact.role' => 'client',
            'pact.url' => 'https://askmydocsdev.test',
            'pact.handler' => ChatHandler::class,
            'pact.queue' => ['connection' => null, 'name' => null],
            'pact.contract_path' => $sdk.'/resources/contracts/agent-chat/contract.json',
            'pact.contract_registry' => $sdk.'/resources/contracts/agent-chat/registry.json',
        ]);
        $this->app->register(ClientServiceProvider::class);
        $this->queueManager = $this->app['queue'];
        Queue::fake();
    }

    public function test_an_active_account_can_select_a_project_without_email_verification(): void
    {
        $parameters = $this->authorizeParameters();
        $subject = $this->subject();
        $user = User::query()->findOrFail($subject->user_id);
        $user->forceFill(['email_verified_at' => null])->save();
        $this->actingAsWithoutTenant($user, 'web');

        $authorize = route('pact.oauth.authorize', $parameters);
        $choice = $this->get($authorize)->assertOk()->assertSee($subject->project_key);
        $this->selectProject($subject, $choice)->assertRedirect(route('pact.oauth.authorize', [
            ...$parameters, 'pact_consent' => $choice->viewData('consentId'),
        ]));
        $this->assertNotNull(app(SubjectResolver::class)->find((string) $subject->id));

        $this->get(route('pact.oauth.authorize', [
            ...$parameters,
            'redirect_uri' => 'https://master.test/other',
        ]))->assertForbidden();

        $user->forceFill(['is_active' => false])->save();
        $this->get($authorize)->assertForbidden();
        $this->assertNull(app(SubjectResolver::class)->find((string) $subject->id));
    }

    public function test_approval_restarts_project_selection_if_the_tenant_changed(): void
    {
        $parameters = $this->authorizeParameters();
        $oauth = $this->mockAuthorizationServer();
        $subject = $this->subject();
        $this->actingAsWithoutTenant(User::query()->findOrFail($subject->user_id), 'web');
        $authorize = route('pact.oauth.authorize', $parameters);
        $choice = $this->get($authorize)->assertOk();
        $consent = $this->openConsent($subject, $choice);
        $form = $this->consentFields($consent);
        $approve = route('pact.oauth.approve');
        $this->withSession([AuthorizeTenantHeader::ACTIVE_TENANT_SESSION_KEY => 'another-tenant'])
            ->post($approve, $form)
            ->assertStatus(303)
            ->assertRedirect($authorize)
            ->assertSessionMissing('authToken');
        $this->assertDatabaseMissing('pact_client_consents', ['id' => $form['pact_consent']]);

        $newChoice = $this->get($authorize)->assertOk()->assertSee('Scegli di nuovo il progetto');
        $newForm = $this->consentFields($this->openConsent($subject, $newChoice));
        $this->assertNotSame($form['auth_token'], $newForm['auth_token']);

        $callback = $parameters['redirect_uri'].'?code=example&state='.$parameters['state'];
        $oauth->expects($this->once())->method('completeAuthorizationRequest')
            ->with($this->callback(fn (AuthorizationRequest $request): bool => $request->isAuthorizationApproved()
                && $request->getUser()?->getIdentifier() === (string) $subject->id))
            ->willReturn(new Response(302, ['Location' => $callback]));
        $this->post($approve, $newForm)
            ->assertOk()->assertViewIs('pact-client.return')->assertViewHas('callback', $callback);
    }

    public function test_two_tabs_keep_their_project_selection_and_consent_independent(): void
    {
        $first = $this->authorizeParameters();
        $second = [...$first, 'state' => Str::random(40)];
        $oauth = $this->mockAuthorizationServer();
        $subjectA = $this->subject();
        ProjectMembership::query()->create([
            'user_id' => $subjectA->user_id, 'tenant_id' => 'other-tenant', 'project_key' => 'handbook', 'role' => 'member',
        ]);
        $subjectB = Subject::query()->create([
            'user_id' => $subjectA->user_id, 'tenant_id' => 'other-tenant', 'project_key' => 'handbook',
        ]);
        $this->actingAsWithoutTenant(User::query()->findOrFail($subjectA->user_id), 'web');

        $choiceA = $this->get(route('pact.oauth.authorize', $first))->assertOk();
        $choiceB = $this->get(route('pact.oauth.authorize', $second))->assertOk();
        $selectedA = $this->selectProject($subjectA, $choiceA)->assertStatus(303)->headers->get('Location');
        $formA = $this->consentFields($this->get($selectedA)->assertOk()->assertViewIs('pact::consent'));
        $formB = $this->consentFields($this->openConsent($subjectB, $choiceB));
        $this->assertSame($formA, $this->consentFields($this->get($selectedA)->assertOk()));

        $approve = route('pact.oauth.approve');
        $this->post($approve, [...$formA, 'auth_token' => $formB['auth_token']])->assertConflict();
        $sessionId = session()->getId();
        $this->withCookie(config('session.cookie'), Str::random(40))->post($approve, $formA)->assertConflict();
        $this->withCookie(config('session.cookie'), $sessionId);
        $oauth->expects($this->exactly(2))->method('completeAuthorizationRequest')
            ->willReturnCallback(function (AuthorizationRequest $request) use ($first, $second, $subjectA, $subjectB): Response {
                $this->assertTrue($request->isAuthorizationApproved());
                $expected = match ($request->getState()) {
                    $first['state'] => $subjectA,
                    $second['state'] => $subjectB,
                };
                $this->assertSame((string) $expected->id, $request->getUser()?->getIdentifier());

                return new Response(302, ['Location' => $first['redirect_uri'].'?state='.$request->getState()]);
            });
        $this->post($approve, $formA)->assertOk()->assertViewIs('pact-client.return')->assertSessionMissing('authToken');
        $this->post($approve, $formA)->assertConflict();
        $this->post($approve, $formB)->assertOk()->assertViewIs('pact-client.return')->assertSessionMissing('authToken');
    }

    public function test_expired_consent_and_a_bare_authorization_url_explain_how_to_restart(): void
    {
        $authorize = route('pact.oauth.authorize', $this->authorizeParameters());
        $this->mockAuthorizationServer()->expects($this->never())->method('completeAuthorizationRequest');
        $subject = $this->subject();
        $this->actingAsWithoutTenant(User::query()->findOrFail($subject->user_id), 'web');
        $choice = $this->get($authorize)->assertOk();
        $form = $this->consentFields($this->openConsent($subject, $choice));

        $this->travel(11)->minutes();
        $this->post(route('pact.oauth.approve'), $form)
            ->assertConflict()->assertViewIs('pact-client.restart')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->get(route('pact.oauth.authorize'))->assertBadRequest()->assertViewIs('pact-client.restart');
        $this->get($authorize)->assertOk();
        $this->assertDatabaseMissing((new PendingConsent)->getTable(), ['id' => $form['pact_consent']]);
    }

    public function test_diagnostic_ping_does_not_enqueue_an_askmydocs_turn(): void
    {
        config(['pact.handler' => null, 'pact.contract_path' => null, 'pact.contract_registry' => null]);
        $connection = $this->connection($this->subject());
        $task = $this->submit($connection, ['message' => 'proof of connectivity']);

        $this->assertTrue(app(Worker::class)->workOnce());
        $task->refresh();
        $this->assertSame('TASK_STATE_COMPLETED', $task->state);
        $this->assertSame(['pong' => true, 'message' => 'proof of connectivity'], data_get($task->value, 'artifacts.0.parts.0.data'));
        Queue::assertNothingPushed();
    }

    public function test_scoped_turn_is_idempotent_and_answers_a_correlated_clarification(): void
    {
        config(['agent.queue' => 'shared-agent']);
        $subject = $this->subject();
        $connection = $this->connection($subject);
        $task = $this->submit($connection, [
            'message' => 'Quale guida descrive questo passaggio?',
            'coordinator' => ['endpoint' => 'https://master.test/pact/mcp', 'federation_id' => $connection->federation_id, 'member_id' => $connection->member_id],
        ]);
        $this->assertTrue(app(Worker::class)->workOnce());
        $run = AgentRun::query()->forTenant($subject->tenant_id)->sole();
        $this->assertSame((int) $subject->user_id, (int) $run->user_id);
        $this->assertSame($subject->project_key, $run->project_key);
        $this->assertSame($task->id, $run->input_json['pact_client_task_id']);
        Queue::assertPushedOn('shared-agent', ExecuteAgentRunJob::class);
        if (method_exists(TaskService::class, 'reportProgress')) {
            app(AgentEventPublisher::class)->publish($run, 'retrieval.started', 'retrieval.started');
            $progress = $this->rpc($connection, 'GetTask', ['id' => $task->id])['metadata'][Pact::CORE_URI]['progress'];
            $this->assertSame('Sto cercando nei documenti…', $progress['stage']);
            $this->assertNull($progress['percentage']);
            app(TaskAccess::class)->reportProgress($run, 'Sto verificando le fonti…');
            $latest = $this->rpc($connection, 'GetTask', ['id' => $task->id])['metadata'][Pact::CORE_URI]['progress'];
            $this->assertSame('Sto verificando le fonti…', $latest['stage']);
            $this->assertGreaterThan($progress['sequence'], $latest['sequence']);
        }

        // Deliver the poll after the initial PACT lease has completed.
        $this->travel(4)->seconds();
        $this->assertTrue(app(Worker::class)->workOnce());
        $this->assertSame(1, AgentRun::query()->forTenant($subject->tenant_id)->count());
        $run->update(['status' => AgentRun::STATUS_PARTIAL, 'result_json' => ['response' => [
            'answer' => 'A quale guida ti riferisci?',
            'grounding' => ['reason' => 'focus_ambiguous'],
        ]]]);

        $this->travel(4)->seconds();
        $this->assertTrue(app(Worker::class)->workOnce());
        $task->refresh();
        $this->assertSame('TASK_STATE_INPUT_REQUIRED', $task->state);
        $question = $task->value['metadata'][Pact::CORE_URI]['questions'][0];
        $this->rpc($connection, 'SendMessage', ['message' => [
            'role' => 'ROLE_USER', 'messageId' => 'follow-up', 'taskId' => $task->id,
            'contextId' => $task->value['contextId'], 'parts' => [['data' => ['message' => 'Guida di installazione']]],
            'metadata' => [Pact::CORE_URI => $this->metadata('follow-up') + ['answers' => [[
                'response_to' => $question['question_id'], 'task_id' => $task->id, 'value' => ['text' => 'Guida di installazione'],
            ]]]],
        ]]);
        $this->assertTrue(app(Worker::class)->workOnce());
        $followup = AgentRun::query()->forTenant($subject->tenant_id)->where('id', '!=', $run->id)->sole();
        $this->assertSame($run->conversation_id, $followup->conversation_id);
        $this->assertSame('Guida di installazione', $followup->input_json['question']);
        Queue::assertPushedOn('shared-agent', ExecuteAgentRunJob::class, fn ($job) => $job->agentRunId === $followup->id);
        $followup->update(['status' => AgentRun::STATUS_COMPLETED, 'result_json' => ['response' => [
            'answer' => 'Consulta il capitolo Installazione.',
            'citations' => [['title' => 'Guida di installazione']],
        ]]]);

        $this->travel(4)->seconds();
        $this->assertTrue(app(Worker::class)->workOnce());
        $task->refresh();
        $this->assertSame('TASK_STATE_COMPLETED', $task->state);
        $this->assertSame([
            'text' => 'Consulta il capitolo Installazione.',
            'sources' => [['title' => 'Guida di installazione']],
        ], data_get($task->value, 'artifacts.0.parts.0.data'));
    }

    public function test_the_pact_worker_hands_off_new_tasks_to_the_shared_agent_queue(): void
    {
        config([
            'queue.default' => 'database',
            'agent.queue' => 'shared-agent',
            'pact.queue.name' => 'shared-agent',
        ]);
        $subject = $this->subject();
        $connection = $this->connection($subject);
        $this->submit($connection, [
            'message' => 'Qual è la risposta?',
            'coordinator' => ['endpoint' => 'https://master.test/pact/mcp', 'federation_id' => $connection->federation_id, 'member_id' => $connection->member_id],
        ]);

        $worker = app(Worker::class);
        $this->assertTrue($worker->workOnce());
        Queue::assertPushedOn('shared-agent', ExecuteTaskJob::class);
        Queue::assertNotPushed(ExecuteAgentRunJob::class);

        Queue::pushed(ExecuteTaskJob::class)->sole()->handle($worker);

        $run = AgentRun::query()->forTenant($subject->tenant_id)->sole();
        Queue::assertPushedOn('shared-agent', ExecuteAgentRunJob::class, fn ($job) => $job->agentRunId === $run->id);
    }

    public static function sharedQueues(): array
    {
        return [
            'session workers available' => [true, 'shared-session', 'conversation'],
            'serial fallback' => [false, 'shared-agent', null],
        ];
    }

    public static function researchQueues(): array
    {
        return [
            'session and research workers' => [true, ['shared-session', 'shared-session', 'shared-agent', 'shared-agent', 'shared-session']],
            'serial fallback' => [false, ['shared-agent', 'shared-agent']],
        ];
    }

    #[DataProvider('researchQueues')]
    public function test_shared_workers_return_a_scoped_knowledge_search_to_pact(bool $sessionWorkers, array $researchQueues): void
    {
        config([
            'queue.default' => 'database',
            'queue.connections.database.after_commit' => false,
            'pact.queue.name' => 'shared-agent',
            'agent.queue' => 'shared-agent',
            'agent.waves.enabled' => true,
            'agent.concurrent_session' => true,
            'agent.verify_session_workers' => true,
            'agent.session_queue' => 'shared-session',
            'agent.planner.mode' => 'classic',
            'reasoning.enabled' => true,
            'agent.grounding.enabled' => false,
            'kb.investigation.enabled' => false,
        ]);
        Queue::except([ExecuteTaskJob::class, ExecuteAgentRunJob::class]);
        if ($sessionWorkers) {
            (new AgentSessionWorkers)->observe(new Looping('database', 'shared-session'));
            (new AgentSessionWorkers)->observe(new Looping('database', 'shared-agent'));
        }
        $subject = $this->subject();
        $connection = $this->connection($subject);
        $question = 'Come si installa il dispositivo?';
        $fact = 'Collega il dispositivo alla presa di rete.';
        $document = KnowledgeDocument::query()->create([
            'tenant_id' => $subject->tenant_id, 'project_key' => $subject->project_key, 'source_type' => 'pdf',
            'title' => 'Manuale di installazione', 'source_path' => 'manuals/install.pdf', 'mime_type' => 'application/pdf',
            'status' => 'active', 'document_hash' => hash('sha256', $fact), 'version_hash' => hash('sha256', 'manual-v1'),
        ]);
        $chunk = $document->chunks()->create([
            'tenant_id' => $subject->tenant_id, 'project_key' => $subject->project_key, 'chunk_order' => 0,
            'chunk_text' => $fact, 'chunk_hash' => hash('sha256', $fact),
        ]);
        $search = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $search->shouldReceive('retrieve')->once()->withArgs(fn (string $query, string $project) =>
            $query === 'installazione dispositivo' && $project === $subject->project_key
                && app(TenantContext::class)->current() === $subject->tenant_id)
            ->andReturn(new SearchResult(collect([['chunk_id' => $chunk->id, 'chunk_text' => $fact,
                'document' => $document->toArray()]]), collect(), collect()));
        $this->app->instance(ChatRetrievalService::class, $search);
        $ai = Mockery::mock(AiManager::class);
        $focus = ['topic' => 'dispositivo', 'identifiers' => [], 'aspect' => 'installazione', 'fields' => []];
        $ai->shouldReceive('chatWithProvider')->once()->andReturn(new AiResponse(json_encode([
            'language' => 'it', 'intent' => $question, 'action' => 'research', 'kb_queries' => ['installazione dispositivo'],
            'mentions' => [], 'references_previous_turn' => false, 'context_mode' => 'new', 'requires_research' => true,
            'requires_composition' => false, 'follow_up_target' => 'sources',
            'transition' => 'new', 'focus' => $focus, 'resolved_references' => [], 'needs_clarification' => false, 'clarification' => '',
            'subquestions' => [[...$focus, 'question' => $question, 'kb_queries' => ['installazione dispositivo'],
                'context_mode' => 'new', 'requires_research' => true]],
        ], JSON_THROW_ON_ERROR), 'fixture', 'fixture-interpreter'));
        $ai->shouldReceive('chatWithHistory')->andReturnUsing(function (string $system, array $messages, array $options) use ($fact): AiResponse {
            $input = json_decode($messages[0]['content'], true, flags: JSON_THROW_ON_ERROR);
            $tool = $options['tool_choice']['function']['name'];
            if ($tool === 'submit_agent_plan') {
                $arguments = $input['completed_actions'] === [] ? ['decision' => 'tools', 'actions' => [[
                    'id' => 'lookup', 'tool' => 'search_knowledge_base', 'arguments' => ['query' => 'installazione dispositivo'],
                    'depends_on' => [], 'purpose' => 'Recupera il manuale di installazione',
                ]]] : ['decision' => 'answer', 'actions' => []];
            } else {
                $this->assertSame('submit_agent_answer', $tool);
                $source = $input['evidence']['documents'][0];
                $arguments = ['completeness' => 'complete', 'claims' => [['text' => $fact, 'quote' => $fact,
                    'document_id' => $source['document_id'], 'tool_execution_id' => null, 'evidence_hash' => $source['evidence'][0]['evidence_hash'],
                    'subquestion_id' => 0]],
                    'limitations' => [], 'requires_selection' => false, 'render_table' => false];
            }

            return new AiResponse('', 'fixture', 'fixture-agent', toolCalls: [['name' => $tool, 'arguments' => $arguments]]);
        });
        $this->app->instance(AiManager::class, $ai);

        $task = $this->submit($connection, [
            'message' => $question,
            'coordinator' => ['endpoint' => 'https://master.test/pact/mcp', 'federation_id' => $connection->federation_id, 'member_id' => $connection->member_id],
        ]);
        $pactWorker = app(Worker::class);
        $queueWorker = new QueueWorker($this->queueManager, $this->app['events'], app(ExceptionHandler::class), static fn () => false);
        $options = new WorkerOptions(sleep: 0);
        $this->assertTrue($pactWorker->workOnce());
        $this->assertSame('shared-agent', DB::table('jobs')->sole()->queue);
        $queueWorker->runNextJob('database', 'shared-agent', $options);
        $run = AgentRun::query()->forTenant($subject->tenant_id)->sole();
        foreach ($researchQueues as $step => $queue) {
            $this->assertSame($queue, DB::table('jobs')->sole()->queue, 'Research step '.($step + 1));
            $queueWorker->runNextJob('database', $queue, $options);
        }
        $this->assertSame(AgentRun::STATUS_COMPLETED, $run->refresh()->status, (string) $run->error_code);
        $this->assertSame('search_knowledge_base', $run->toolExecutions()->where('status', 'completed')->sole()->tool_name);

        $this->travel(4)->seconds();
        $this->assertTrue($pactWorker->workOnce());
        $queueWorker->runNextJob('database', 'shared-agent', $options);
        $returned = $this->rpc($connection, 'GetTask', ['id' => $task->id]);
        $this->assertSame('TASK_STATE_COMPLETED', data_get($returned, 'status.state'));
        $this->assertStringContainsString($fact, data_get($returned, 'artifacts.0.parts.0.data.text'));
        $this->assertSame($document->id, data_get($returned, 'artifacts.0.parts.0.data.sources.0.document_id'));
        $this->assertDatabaseEmpty('jobs');

        $this->verifyReplyFollowUp($connection, $subject, $task, $document, $pactWorker, $queueWorker, $options);
    }

    private function verifyReplyFollowUp(Connection $connection, Subject $subject, Task $task, KnowledgeDocument $document,
        Worker $pactWorker, QueueWorker $queueWorker, WorkerOptions $options): void
    {
        PactRoutes::register($this->app['router']);
        [$endpoint, $headers] = $this->peerEndpoint($connection, $subject);
        config(['reasoning.selective_validation' => true]);
        $step = 'Verifica che la spia di alimentazione sia accesa.';
        $guide = $document->replicate();
        $guide->forceFill(['title' => 'Guida di avvio', 'source_path' => 'manuals/check.pdf',
            'document_hash' => hash('sha256', $step), 'version_hash' => hash('sha256', $step)])->save();
        $chunk = $guide->chunks()->create(['tenant_id' => $subject->tenant_id, 'project_key' => $subject->project_key,
            'chunk_order' => 0, 'chunk_text' => $step, 'chunk_hash' => hash('sha256', $step)]);
        $search = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $search->shouldReceive('retrieve')->twice()->withArgs(fn ($query, $project, $filters) =>
            $project === $subject->project_key && $filters->projectKeys === [$subject->project_key]
            && app(TenantContext::class)->current() === $subject->tenant_id)
            ->andReturn(new SearchResult(collect([['chunk_id' => $chunk->id, 'chunk_text' => $step,
                'document' => $guide->toArray()]]), collect(), collect()));
        $this->app->instance(ChatRetrievalService::class, $search);
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->twice()->andReturnUsing(function ($system, $messages) use ($step) {
            $this->assertStringContainsString($step, json_encode($messages, JSON_UNESCAPED_UNICODE));
            $result = str_contains($system, 'Review the case')
                ? ['source' => 1, 'kind' => 'procedure', 'quote' => $step, 'action' => $step]
                : ['language' => 'it', 'operator_language' => 'it', 'draft' => 'Collega il dispositivo alla presa di rete. '.$step,
                    'explanation' => 'La guida indica come controllare l’alimentazione.', 'findings' => [1, 2]];
            return new AiResponse(json_encode($result), 'fixture', 'fixture-agent', finishReason: 'stop');
        });
        $this->app->instance(AiManager::class, $ai);
        $coordinator = ['endpoint' => 'https://master.test/pact/mcp', 'federation_id' => $connection->federation_id, 'member_id' => $connection->member_id];
        $next = $this->postJson($endpoint, ['jsonrpc' => '2.0', 'id' => 'reply', 'method' => 'SendMessage', 'params' => ['message' => [
            'role' => 'ROLE_USER', 'messageId' => 'reply', 'parts' => [['data' => ['message' => 'Cosa devo rispondere al cliente?', 'coordinator' => $coordinator]]],
            'metadata' => [Pact::CORE_URI => $this->metadata('reply'), ResearchUpdates::URI => ['previous_task_id' => $task->id]],
        ]]], $headers)->assertOk()->json('result.task.id');
        $this->assertNotEmpty($next);
        $this->assertTrue($pactWorker->workOnce());
        $queueWorker->runNextJob('database', 'shared-agent', $options);
        $run = AgentRun::query()->forTenant($subject->tenant_id)->latest('id')->firstOrFail();
        $this->assertTrue($run->input_json['verified_research'] ?? false);
        $queueWorker->runNextJob('database', DB::table('jobs')->sole()->queue, $options);
        $this->assertSame('completed', $run->refresh()->status, json_encode([$run->error_code, $run->result_json['stop_reason'] ?? null]));
        $this->travel(4)->seconds();
        $this->assertTrue($pactWorker->workOnce());
        $queueWorker->runNextJob('database', 'shared-agent', $options);
        $returned = $this->rpc($connection, 'GetTask', ['id' => $next]);
        $this->assertSame('TASK_STATE_COMPLETED', data_get($returned, 'status.state'));
        $this->assertStringContainsString($step, data_get($returned, 'artifacts.0.parts.0.data.text'));
        $this->assertStringContainsString('Risposta da inviare (it)', data_get($returned, 'artifacts.0.parts.0.data.text'));
        $this->assertStringContainsString('Perché questa risposta (it)', data_get($returned, 'artifacts.0.parts.0.data.text'));
        $this->assertSame([$document->id, $guide->id], array_column(data_get($returned, 'artifacts.0.parts.0.data.sources'), 'document_id'));
        $this->assertDatabaseEmpty('jobs');
    }

    public function test_pact_peer_reads_each_result_and_can_submit_a_follow_up_while_work_is_pending(): void
    {
        config(['agent.waves.enabled' => true, 'agent.concurrent_session' => true, 'agent.verify_session_workers' => false,
            'connector-api.ssrf.resolve_dns' => false]);
        PactRoutes::register($this->app['router']);
        $subject = $this->subject();
        $connection = $this->connection($subject);
        [$endpoint, $headers] = $this->peerEndpoint($connection, $subject);
        $coordinator = ['endpoint' => 'https://master.test/pact/mcp', 'federation_id' => $connection->federation_id, 'member_id' => $connection->member_id];
        $task = $this->submit($connection, ['message' => 'Find the order and supporting documents.', 'coordinator' => $coordinator]);
        $handler = app(ChatHandler::class);
        $start = fn (Task $task) => $handler->handle(new AgentContext($task->id, $task->user_id, $task->checkpoint['input'],
            $task->checkpoint, federationId: $task->federation_id, invocationId: 'invocation-'.$task->id));
        $this->assertSame('waiting', $start($task)->state);
        $run = AgentRun::query()->forTenant($subject->tenant_id)->sole();
        $run->update(['status' => AgentRun::STATUS_RUNNING]);
        $context = AgentExecutionContext::fromRun($run);
        $context->activate();
        $route = $this->apiRoute($subject, 'api_orders', 'GET');
        $definition = app(AgentToolRegistry::class)->forResearch($run, $context)['api_orders'];
        Http::fake(['api.example.test/*' => Http::response(['data' => [['id' => 'ORD-1042', 'status' => 'shipped', 'password' => 'hidden']]])]);
        $result = app(AgentServerToolRunner::class)->execute($definition, [], $context, $run, new AgentBudgetTracker($run));
        $this->assertSame('shipped', data_get($result->body, 'data.0.status'), json_encode($result->body, JSON_THROW_ON_ERROR));
        $api = $run->toolExecutions()->create(['logical_index' => 1, 'tool_name' => 'api_orders', 'tool_kind' => 'api',
            'api_route_id' => $route->id, 'result_meta_json' => ['result' => $result->body], 'status' => 'completed', 'physical_request_count' => 1]);
        $run->toolExecutions()->create(['logical_index' => 2, 'tool_name' => 'search_knowledge_base', 'tool_kind' => 'knowledge', 'status' => 'running']);
        $evidence = app(AgentEvidenceFactory::class)->empty();
        $evidence->addToolResult($definition, [], $result->body, $api->id);
        app(\App\Agent\AgentResearchResults::class)->publish($run, $api, $evidence, ['tool_display_name' => 'Orders']);

        $get = fn (?int $cursor = null) => $this->postJson($endpoint, ['jsonrpc' => '2.0', 'id' => 'read', 'method' => 'GetTask',
            'params' => ['id' => $task->id]], $headers + ($cursor === null ? [] : ['AskMyDocs-Research-After' => (string) $cursor]))->assertOk()->json('result');
        $snapshot = $get();
        $this->assertSame('TASK_STATE_WORKING', $snapshot['status']['state']);
        $sdk = base_path('vendor/pact-protocol/laravel/resources/contracts/agent-chat/registry.json');
        (new \Pact\Client('https://askmydocsdev.test', '', app(TaskService::class)->contract(), $sdk))
            ->task(json_decode(json_encode($snapshot, JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR));
        $research = $snapshot['metadata'][ResearchUpdates::URI];
        $this->assertSame(['total' => 2, 'running' => 1, 'completed' => 1, 'failed' => 0], $research['progress']);
        $this->assertSame($research, $get(0)['metadata'][ResearchUpdates::URI]);
        $this->assertSame('shipped', data_get($research, 'updates.0.data.records.0.status'), json_encode($research, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('password', json_encode($research, JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('shipped', Message::query()->findOrFail($research['updates'][0]['data']['message_id'])->content);
        $this->assertSame([], $get($research['cursor'])['metadata'][ResearchUpdates::URI]['updates']);

        $followUp = $this->postJson($endpoint, ['jsonrpc' => '2.0', 'id' => 'next', 'method' => 'SendMessage', 'params' => ['message' => [
            'role' => 'ROLE_USER', 'messageId' => 'follow-up', 'parts' => [['data' => ['message' => 'Who is the customer?', 'coordinator' => $coordinator]]],
            'metadata' => [Pact::CORE_URI => $this->metadata('follow-up'), ResearchUpdates::URI => ['previous_task_id' => $task->id]],
        ]]], $headers)->assertOk();
        $followUpTask = Task::query()->findOrFail($followUp->json('result.task.id'));
        $this->assertSame('waiting', $start($followUpTask)->state);
        $next = AgentRun::query()->forTenant($subject->tenant_id)->where('id', '>', $run->id)->sole();
        $this->assertSame($run->conversation_id, $next->conversation_id);
        $this->assertSame(AgentRun::STATUS_RUNNING, $run->fresh()->status);
    }

    #[DataProvider('sharedQueues')]
    public function test_a_new_task_uses_the_shared_queue_after_commit(bool $sessionWorkers, string $queue, ?string $stage): void
    {
        config([
            'queue.default' => 'database',
            'queue.connections.database.after_commit' => false,
            'agent.waves.enabled' => true,
            'agent.concurrent_session' => true,
            'agent.verify_session_workers' => true,
            'agent.session_queue' => 'shared-session',
            'agent.queue' => 'shared-agent',
        ]);
        Queue::except(ExecuteAgentRunJob::class);
        if ($sessionWorkers) {
            (new AgentSessionWorkers)->observe(new Looping('database', 'shared-session'));
            (new AgentSessionWorkers)->observe(new Looping('database', 'shared-agent'));
        }

        $subject = $this->subject();
        $connection = $this->connection($subject);
        $this->submit($connection, [
            'message' => 'Qual è la risposta?',
            'coordinator' => ['endpoint' => 'https://master.test/pact/mcp', 'federation_id' => $connection->federation_id, 'member_id' => $connection->member_id],
        ]);

        DB::transaction(function (): void {
            $this->assertTrue(app(Worker::class)->workOnce());
            $this->assertDatabaseEmpty('jobs');
        });

        $run = AgentRun::query()->forTenant($subject->tenant_id)->sole();
        $message = DB::table('jobs')->sole();
        $job = unserialize(json_decode($message->payload, true, flags: JSON_THROW_ON_ERROR)['data']['command']);
        $this->assertSame($queue, $message->queue);
        $this->assertSame($stage, $job->sessionStage);
        $this->assertSame($run->id, $job->agentRunId);
        $this->assertNull($job->connection);
    }

    public function test_a_failed_queue_publish_does_not_leave_a_pact_run_waiting(): void
    {
        Queue::beforePushing(function (object $job): void {
            if ($job instanceof ExecuteAgentRunJob) {
                throw new \RuntimeException('Queue unavailable');
            }
        });

        $subject = $this->subject();
        $connection = $this->connection($subject);
        $task = $this->submit($connection, [
            'message' => 'Qual è la risposta?',
            'coordinator' => ['endpoint' => 'https://master.test/pact/mcp', 'federation_id' => $connection->federation_id, 'member_id' => $connection->member_id],
        ]);
        $this->assertTrue(app(Worker::class)->workOnce());
        $run = AgentRun::query()->forTenant($subject->tenant_id)->sole();
        $this->assertSame(AgentRun::STATUS_FAILED, $run->status);
        $this->assertSame('session_dispatch_failed', $run->error_code);
        Queue::assertNotPushed(ExecuteAgentRunJob::class);

        $this->travel(4)->seconds();
        $this->assertTrue(app(Worker::class)->workOnce());
        $this->assertSame('TASK_STATE_FAILED', $task->refresh()->state);
    }

    public function test_structured_briefs_are_readable_for_new_and_existing_pact_messages(): void
    {
        if (! method_exists(AgentContext::class, 'readableMessage')) {
            $this->markTestSkipped('Requires the structured-call SDK.');
        }

        $subject = $this->subject();
        $connection = $this->connection($subject);
        $body = json_encode([
            'task_id' => (string) Str::uuid(), 'run_id' => (string) Str::uuid(), 'revision' => 2, 'kind' => 'execution',
            'work' => ['task' => ['title' => 'Controlla le guide', 'description' => 'Confronta le fonti disponibili.', 'specifications' => 'Cita la guida.'], 'attachments' => [], 'handoffs' => []],
        ], JSON_THROW_ON_ERROR);
        $task = $this->submit($connection, [
            'message' => $body,
            'coordinator' => ['endpoint' => 'https://master.test/pact/mcp', 'federation_id' => $connection->federation_id, 'member_id' => $connection->member_id],
        ]);
        $this->assertTrue(app(Worker::class)->workOnce());
        $run = AgentRun::query()->forTenant($subject->tenant_id)->sole();
        $message = Message::query()->forTenant($subject->tenant_id)->findOrFail($run->input_json['user_message_id']);
        $readable = "Controlla le guide\n\nConfronta le fonti disponibili.\n\nSpecifiche\nCita la guida.";
        $this->assertSame($readable, $run->input_json['question']);
        $this->assertSame($readable, $message->content);
        $this->assertSame($body, $task->fresh()->checkpoint['input']['message']);

        $message->update(['content' => $body]);
        $user = User::query()->findOrFail($subject->user_id);
        app(TenantContext::class)->set($subject->tenant_id);
        $url = '/conversations/'.$run->conversation_id.'/messages';
        app('router')->getRoutes()->match(Request::create($url))->middleware(SubstituteBindings::class);
        $this->actingAsWithoutTenant($user, 'web')->withHeader('X-Tenant-Id', $subject->tenant_id)
            ->getJson($url)
            ->assertOk()->assertJsonPath('0.content', $readable);
        $this->assertSame($body, $message->fresh()->content);
    }

    public function test_a_foreign_connection_cannot_read_a_task_and_removed_membership_blocks_work(): void
    {
        $subject = $this->subject();
        $connection = $this->connection($subject);
        $other = $this->connection($this->subject());
        $task = $this->submit($connection, [
            'message' => 'Qual è la risposta?',
            'coordinator' => ['endpoint' => 'https://master.test/pact/mcp', 'federation_id' => $connection->federation_id, 'member_id' => $connection->member_id],
        ]);
        try {
            $this->rpc($other, 'GetTask', ['id' => $task->id]);
            $this->fail('A different subject must not see this task.');
        } catch (PactError $error) {
            $this->assertSame('TASK_NOT_FOUND', $error->errorCode);
        }

        ProjectMembership::query()->forTenant($subject->tenant_id)->where('user_id', $subject->user_id)->delete();
        $this->assertNull(app(SubjectResolver::class)->find((string) $subject->id));
        $this->assertTrue(app(Worker::class)->workOnce());
        $this->assertSame('TASK_STATE_FAILED', $task->refresh()->state);
        Queue::assertNothingPushed();

        $connection->update(['status' => 'revoked']);
        $this->assertFalse(app(TaskAccess::class)->permits($task));
    }

    public function test_an_unavailable_agent_reports_a_retryable_error(): void
    {
        $subject = $this->subject();
        $connection = $this->connection($subject);
        $task = $this->submit($connection, [
            'message' => 'Qual è la risposta?',
            'coordinator' => ['endpoint' => 'https://master.test/pact/mcp', 'federation_id' => $connection->federation_id, 'member_id' => $connection->member_id],
        ]);
        $this->assertTrue(app(Worker::class)->workOnce());
        AgentRun::query()->forTenant($subject->tenant_id)->sole()->update([
            'status' => AgentRun::STATUS_PARTIAL,
            'result_json' => ['response' => [
                'answer' => 'Riprova tra poco.',
                'grounding' => ['reason' => 'question_interpretation_unavailable'],
            ]],
        ]);

        $this->travel(4)->seconds();
        $this->assertTrue(app(Worker::class)->workOnce());
        $this->assertSame('TASK_STATE_FAILED', $task->refresh()->state);
        $error = $task->value['metadata'][Pact::CORE_URI]['error'];
        $this->assertSame('AGENT_UNAVAILABLE', $error['code']);
        $this->assertTrue($error['retryable']);
    }

    public function test_reauthorization_cannot_restart_work_from_a_previous_generation(): void
    {
        $connection = $this->connection($this->subject());
        $connection->update(['metadata' => ['generation' => 1]]);
        $task = $this->submit($connection, [
            'message' => 'Quale guida descrive questo passaggio?',
            'coordinator' => ['endpoint' => 'https://master.test/pact/mcp', 'federation_id' => $connection->federation_id, 'member_id' => $connection->member_id],
        ]);
        $connection->update(['metadata' => ['generation' => 2]]);

        $this->assertTrue(app(Worker::class)->workOnce());
        $this->assertSame('TASK_STATE_FAILED', $task->refresh()->state);
        Queue::assertNothingPushed();
    }

    public function test_only_authorized_idempotent_api_reads_are_available_and_executed(): void
    {
        config(['connector-api.ssrf.resolve_dns' => false]);
        Http::fake(['api.example.test/*' => Http::response(['data' => [['id' => 'manual-1']]])]);
        $subject = $this->subject();
        $connection = $this->connection($subject);
        $this->submit($connection, [
            'message' => 'Controlla il catalogo.',
            'coordinator' => ['endpoint' => 'https://master.test/pact/mcp', 'federation_id' => $connection->federation_id, 'member_id' => $connection->member_id],
        ]);
        $this->assertTrue(app(Worker::class)->workOnce());
        $run = AgentRun::query()->forTenant($subject->tenant_id)->sole();
        $context = AgentExecutionContext::fromRun($run);
        $context->activate();
        $read = $this->apiRoute($subject, 'read_manuals', 'GET');
        $this->apiRoute($subject, 'edit_manuals', 'POST');
        $this->apiRoute($subject, 'foreign_manuals', 'GET', 'private-project');

        $tools = app(AgentToolRegistry::class)->forResearch($run, $context);
        $this->assertArrayHasKey('read_manuals', $tools);
        $this->assertArrayNotHasKey('edit_manuals', $tools);
        $this->assertArrayNotHasKey('foreign_manuals', $tools);
        $this->assertArrayNotHasKey('read_private_session', $tools);

        $runner = app(AgentServerToolRunner::class);
        $budget = new AgentBudgetTracker($run);
        $result = $runner->execute($tools['read_manuals'], [], $context, $run, $budget);
        $this->assertSame([['id' => 'manual-1']], $result->body['data'] ?? null, (string) ($result->body['error'] ?? ''));
        $read->update(['http_method' => 'POST']);

        $this->expectExceptionMessage('api_tool_dependency_unavailable');
        try {
            $runner->execute($tools['read_manuals'], [], $context, $run, $budget);
        } finally {
            Http::assertSentCount(1);
        }
    }

    private function mockAuthorizationServer(): AuthorizationServer
    {
        $server = $this->createMock(AuthorizationServer::class);
        $server->method('validateAuthorizationRequest')->willReturnCallback(static function (ServerRequestInterface $request): AuthorizationRequest {
            $authorization = new AuthorizationRequest;
            $authorization->setGrantTypeId('authorization_code');
            $authorization->setState($request->getQueryParams()['state']);

            return $authorization;
        });
        $this->app->instance(AuthorizationServer::class, $server);

        return $server;
    }

    private function authorizeParameters(): array
    {
        config(['pact.auth.middleware' => [ConsentScope::class]]);
        $this->app->register(PactServiceProvider::class);
        $this->app['router']->getRoutes()->refreshNameLookups();
        $this->withCookie(config('session.cookie'), Str::random(40));

        $client = OAuthClient::query()->create([
            'oauth_client_id' => (string) Str::uuid(),
            'master_url' => 'https://master.test',
            'callback_url' => 'https://master.test/pact/oauth/callback',
        ]);

        return [
            'client_id' => $client->oauth_client_id,
            'redirect_uri' => $client->callback_url,
            'response_type' => 'code',
            'state' => Str::random(40),
            'code_challenge' => str_repeat('a', 43),
            'code_challenge_method' => 'S256',
        ];
    }

    private function openConsent(Subject $subject, TestResponse $choice): TestResponse
    {
        $selected = $this->selectProject($subject, $choice)->assertStatus(303);

        return $this->get($selected->headers->get('Location'))->assertOk()->assertViewIs('pact::consent');
    }

    private function consentFields(TestResponse $consent): array
    {
        return ['pact_consent' => $consent->viewData('consentId'), 'auth_token' => $consent->viewData('authToken')];
    }

    private function selectProject(Subject $subject, TestResponse $choice): TestResponse
    {
        return $this->post(route('pact.oauth.select-project'), [
            'pact_consent' => $choice->viewData('consentId'),
            'project' => hash('sha256', $subject->tenant_id."\0".$subject->project_key),
        ]);
    }

    private function apiRoute(Subject $subject, string $name, string $method, ?string $project = null): ApiRoute
    {
        $project ??= $subject->project_key;
        $connector = ApiConnector::query()->create([
            'tenant_id' => $subject->tenant_id, 'project_key' => $project, 'name' => $name, 'is_active' => true,
        ]);

        return ApiRoute::query()->create([
            'tenant_id' => $subject->tenant_id, 'project_key' => $project, 'api_connector_id' => $connector->id,
            'name' => $name, 'slug' => $name, 'http_method' => $method, 'url' => 'https://api.example.test/'.$name,
            'mode' => 'tool', 'status' => 'active', 'endpoint_type' => 'list', 'items_path' => 'data',
        ]);
    }

    private function peerEndpoint(Connection $connection, Subject $subject): array
    {
        $client = OAuthClient::query()->create(['oauth_client_id' => (string) Str::uuid(),
            'master_url' => $connection->remote_url, 'callback_url' => $connection->remote_url.'/callback']);
        $oauth = Mockery::mock(ResourceServer::class);
        $oauth->shouldReceive('validateAuthenticatedRequest')->andReturnUsing(fn (ServerRequestInterface $request) => $request
            ->withAttribute('oauth_client_id', $client->oauth_client_id)->withAttribute('oauth_user_id', (string) $subject->id)
            ->withAttribute('oauth_access_token_id', 'fixture-access-token'));
        $this->app->instance(ResourceServer::class, $oauth);

        $endpoint = '/'.trim((string) config('pact.prefix', 'pact'), '/').'/agents/'.$connection->member_id.'/a2a';
        $headers = ['A2A-Version' => '1.0', 'A2A-Extensions' => Pact::CORE_URI];
        return [$endpoint, $headers];
    }

    private function subject(): Subject
    {
        $user = User::query()->create(['name' => 'PACT QA', 'email' => Str::uuid().'@example.test', 'password' => Str::random(32)]);
        $user->forceFill(['email_verified_at' => now(), 'is_active' => true])->save();
        ProjectMembership::query()->create([
            'tenant_id' => 'pact-qa', 'project_key' => 'manuals', 'user_id' => $user->id, 'role' => 'member',
        ]);

        return Subject::query()->create(['tenant_id' => 'pact-qa', 'project_key' => 'manuals', 'user_id' => $user->id]);
    }

    private function connection(Subject $subject): Connection
    {
        $connection = Connection::query()->create([
            'id' => (string) Str::uuid(), 'user_id' => (string) $subject->id, 'federation_id' => (string) Str::uuid(),
            'member_id' => 'agent-'.Str::uuid(), 'remote_url' => 'https://master.test', 'remote_user_id' => 'qa', 'status' => 'active',
        ]);
        Member::query()->create([
            'connection_id' => $connection->id, 'federation_id' => $connection->federation_id,
            'member_id' => $connection->member_id, 'user_id' => $connection->user_id, 'active' => true,
        ]);

        return $connection;
    }

    private function submit(Connection $connection, array $input): Task
    {
        $params = ['message' => [
            'role' => 'ROLE_USER', 'messageId' => 'test-message', 'parts' => [['data' => $input]],
            'metadata' => [Pact::CORE_URI => $this->metadata('original')],
        ]];
        $response = $this->rpc($connection, 'SendMessage', $params);
        $this->assertSame($response, $this->rpc($connection, 'SendMessage', $params));

        return Task::query()->findOrFail($response['task']['id']);
    }

    private function metadata(string $key): array
    {
        return ['version' => Pact::VERSION, 'contract' => app(TaskService::class)->contract(), 'idempotency_key' => $key];
    }

    private function rpc(Connection $connection, string $method, array $params): array
    {
        $raw = json_encode(['jsonrpc' => '2.0', 'id' => $method, 'method' => $method, 'params' => $params], JSON_THROW_ON_ERROR);

        return app(TaskService::class)->rpc($connection, $connection->member_id, json_decode($raw, false, 512, JSON_THROW_ON_ERROR), $raw);
    }
}
