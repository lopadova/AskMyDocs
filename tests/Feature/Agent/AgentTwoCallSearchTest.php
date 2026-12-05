<?php

declare(strict_types=1);

namespace Tests\Feature\Agent;

use App\Agent\AgentRunDeadline;
use App\Contracts\AgentRunHandler;
use App\Models\AgentRun;
use App\Models\Conversation;
use App\Models\KbRetrievalProfile;
use App\Models\KnowledgeDocument;
use App\Models\ProjectMembership;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Padosoft\AskMyDocsConnectorApi\Models\ApiConnector;
use Padosoft\AskMyDocsConnectorApi\Models\ApiRoute;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class AgentTwoCallSearchTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['document', false])]
    #[TestWith(['document', true])]
    #[TestWith(['record', false])]
    #[TestWith(['record', true])]
    public function test_worker_completes_an_exact_lookup_with_two_inference_requests(string $kind, bool $concurrent): void
    {
        $this->configure(true);
        $identifier = $kind === 'document' ? 'RET-01' : 'ORDER-42';
        $question = $kind === 'document' ? 'Leggi integralmente il documento RET-01.' : 'Qual è lo stato attuale dell’ordine ORDER-42 in ERP?';
        if ($kind === 'record') $this->route();
        $run = $this->runFor($question, $concurrent);
        if ($kind === 'document') $this->document();
        $requests = [];
        Http::preventStrayRequests();
        Http::fake([
            '93.184.216.34/*' => Http::response(['order' => [['order_code' => 'ORDER-42', 'order_status' => 'Ready']]]),
            'openrouter.ai/api/v1/chat/completions' => function (Request $request) use (&$requests, $identifier, $kind, $question) {
                $submission = data_get($request->data(), 'response_format.json_schema.name', data_get($request->data(), 'tool_choice.function.name'));
                $requests[] = $submission;
                $content = match ($submission) {
                    'chat_question_understanding' => $this->interpretation($question, $kind, $identifier),
                    'select_verified_observations' => ['selection' => [0]],
                    default => throw new \RuntimeException('Unexpected provider request: '.$submission),
                };

                return $this->providerReply($content);
            },
        ]);

        $this->deliver($run);

        $this->assertSame(AgentRun::STATUS_COMPLETED, $run->status, json_encode([$requests, $run->error_code, $run->result_json['initial_plan'] ?? null]));
        $response = $run->result_json['response'];
        $this->assertSame('two_call_search', $response['grounding']['route']);
        $this->assertSame('verified_locally', $response['grounding']['coverage_validation']['status']);
        $this->assertStringContainsString($kind === 'document' ? 'I resi sono accettati entro 30 giorni.' : 'ORDER-42 · status: Ready', $response['answer']);
        $this->assertCount(1, $kind === 'document' ? $response['citations'] : $response['tool_sources']);
        $this->assertSame(['chat_question_understanding', 'select_verified_observations'], $requests);
        Http::assertSentCount($kind === 'document' ? 2 : 3);
        if ($kind === 'record') Http::assertSent(fn (Request $request) => $request->url() === 'https://93.184.216.34/orders?id=ORDER-42');
        $this->assertSame(1, $run->toolExecutions()->count());
        $this->assertSame(2, data_get($run->result_json, 'two_call_search.inference_requests'));
        app(AgentRunHandler::class)->handle($run);
        $this->assertCount(2, $requests);
    }

    #[TestWith(['replayed'])]
    #[TestWith(['changed'])]
    #[TestWith(['revoked'])]
    public function test_finalize_rechecks_a_saved_document_selection(string $scenario): void
    {
        $this->configure(true);
        $question = 'Leggi integralmente il documento RET-01.';
        $run = $this->runFor($question, true);
        $document = $this->document();
        $requests = [];
        Http::preventStrayRequests();
        Http::fake([
            'openrouter.ai/api/v1/chat/completions' => function (Request $request) use (&$requests, $question) {
                $submission = data_get($request->data(), 'response_format.json_schema.name');
                $requests[] = $submission;

                return $this->providerReply(match ($submission) {
                    'chat_question_understanding' => $this->interpretation($question, 'document', 'RET-01'),
                    'select_verified_observations' => ['selection' => [0]],
                });
            },
            'openrouter.ai/api/alpha/decisions' => function () use (&$requests) {
                $requests[] = 'verify_original_operation';

                return Http::response(['error' => 'temporarily unavailable'], 503);
            },
        ]);
        for ($delivery = 0; $delivery < 6 && $run->sessionStage() !== 'ready'; $delivery++) {
            $this->deliverOnce($run);
        }
        $this->assertSame('draft', data_get($run->result_json, 'two_call_search.status'));
        if ($scenario === 'changed') {
            $document->update(['version_hash' => hash('sha256', 'new version with the same text')]);
        } elseif ($scenario === 'revoked') {
            $document->update(['source_acl_enforced_at' => now()]);
        } else {
            $state = $run->result_json;
            $state['session_research']['state'] = 'active';
            $run->update(['result_json' => $state]);
        }
        $this->deliver($run);

        $response = $run->result_json['response'];
        if ($scenario === 'replayed') {
            $this->assertSame(AgentRun::STATUS_COMPLETED, $run->status);
            $this->assertSame([$document->id], array_column($response['citations'], 'document_id'));
            $this->assertSame(['chat_question_understanding', 'select_verified_observations'], $requests);
        } else {
            $this->assertSame(AgentRun::STATUS_PARTIAL, $run->status);
            $this->assertSame('source_changed_or_revoked', data_get($run->result_json, 'two_call_search.reason'));
            $this->assertSame([], $response['citations']);
            $this->assertStringNotContainsString('30 giorni', $response['answer']);
            $this->assertSame(['chat_question_understanding', 'select_verified_observations', 'verify_original_operation'], $requests);
        }
    }

    #[TestWith(['disabled'])]
    #[TestWith(['declined'])]
    #[TestWith(['invalid_id'])]
    #[TestWith(['ambiguous_record'])]
    public function test_leaves_the_two_call_path_when_a_complete_lookup_cannot_be_proved(string $scenario): void
    {
        $enabled = $scenario !== 'disabled';
        $this->configure($enabled);
        $this->route();
        $question = 'Qual è lo stato attuale dell’ordine ORDER-42 in ERP?';
        $run = $this->runFor($question, false);
        $requests = [];
        $records = [['order_code' => 'ORDER-42', 'order_status' => 'Ready']];
        if ($scenario === 'ambiguous_record') $records[] = ['order_code' => 'ORDER-42', 'order_status' => 'Pending'];
        Http::preventStrayRequests();
        Http::fake([
            'openrouter.ai/api/v1/models/*' => Http::response(['data' => ['endpoints' => [['supported_parameters' => []]]]]),
            '93.184.216.34/*' => Http::response(['order' => $records]),
            'openrouter.ai/api/alpha/decisions' => Http::response(['error' => 'fixture'], 403),
            'openrouter.ai/api/v1/chat/completions' => function (Request $request) use ($question, $enabled, $scenario, &$requests) {
                $submission = data_get($request->data(), 'response_format.json_schema.name', data_get($request->data(), 'tool_choice.function.name'));
                $requests[] = $submission;
                if ($submission === 'submit_agent_plan') {
                    if ($enabled) $this->travel(21)->seconds();

                    return $this->toolReply($submission, ['decision' => 'answer', 'actions' => []]);
                }
                if ($submission === 'submit_agent_answer') {
                    return $this->toolReply($submission, ['completeness' => 'insufficient', 'claims' => [],
                        'limitations' => ['fixture'], 'requires_selection' => false, 'render_table' => false]);
                }

                return $this->providerReply(match ($submission) {
                    'chat_question_understanding' => $this->interpretation($question, 'record', 'ORDER-42'),
                    'select_verified_observations' => ['selection' => $scenario === 'invalid_id' ? [10] : []],
                });
            },
        ]);
        try {
            $this->deliver($run);
            if ($enabled) {
                $this->assertSame($scenario === 'ambiguous_record'
                    ? ['chat_question_understanding', 'submit_agent_plan']
                    : ['chat_question_understanding', 'select_verified_observations', 'submit_agent_plan'], $requests);
                $this->assertSame(AgentRun::STATUS_PARTIAL, $run->status);
                $this->assertSame('research_time_limit', $run->result_json['stop_reason']);
                $this->assertSame($scenario === 'ambiguous_record' ? 'ordinary_research_required' : 'selection_unverified',
                    data_get($run->result_json, 'two_call_search.reason'));
            } else {
                $this->assertSame(['chat_question_understanding', 'submit_agent_plan', 'submit_agent_answer'], $requests);
                $this->assertContains($run->status, [AgentRun::STATUS_COMPLETED, AgentRun::STATUS_PARTIAL]);
                $this->assertArrayNotHasKey('two_call_search', $run->result_json);
            }
        } finally {
            $this->travelBack();
        }
    }

    private function configure(bool $enabled): void
    {
        Queue::fake();
        $agentConfig = require dirname(__DIR__, 3).'/config/agent.php';
        config(['agent.two_call_search' => $agentConfig['two_call_search']]);
        config(['queue.default' => 'redis', 'ai.default' => 'openrouter',
            'ai.question_preprocessor.provider' => 'openrouter', 'ai.providers.openrouter.key' => 'fixture',
            'agent.waves.enabled' => true, 'agent.waves.combined_initial_planning' => true,
            'agent.waves.exact_source_fast_path' => false, 'agent.two_call_search.enabled' => $enabled,
            'reasoning.enabled' => true, 'reasoning.selective_validation' => true, 'kb.investigation.enabled' => true]);
    }

    private function deliver(AgentRun $run): void
    {
        for ($delivery = 0; $delivery < 8 && ! $run->isTerminal(); $delivery++) {
            $this->deliverOnce($run);
        }
    }

    private function deliverOnce(AgentRun $run): void
    {
        app(AgentRunDeadline::class)->within($run, now(), 120, fn () => app(AgentRunHandler::class)->handle($run));
        $run->refresh();
    }

    private function runFor(string $question, bool $concurrent): AgentRun
    {
        app(TenantContext::class)->set('acme');
        $user = User::create(['name' => 'Tester', 'email' => 'two-calls@example.test', 'password' => 'password']);
        $this->actingAs($user);
        ProjectMembership::create(['tenant_id' => 'acme', 'project_key' => 'orders', 'user_id' => $user->id, 'role' => 'member']);
        $conversation = Conversation::create(['tenant_id' => 'acme', 'user_id' => $user->id, 'project_key' => 'orders']);
        $message = $conversation->messages()->create(['role' => 'user', 'content' => $question]);

        return AgentRun::create(['run_id' => Str::uuid()->toString(), 'tenant_id' => 'acme', 'project_key' => 'orders',
            'channel' => 'chat', 'actor_type' => 'user', 'actor_id' => (string) $user->id, 'user_id' => $user->id,
            'conversation_id' => $conversation->id, 'locale' => 'it-IT', 'timezone' => 'Europe/Rome',
            'status' => AgentRun::STATUS_QUEUED, 'input_json' => ['question' => $message->content, 'user_message_id' => $message->id,
                'session_evidence' => true, 'concurrent_session' => $concurrent],
            'budget_json' => [], 'counters_json' => [], 'result_json' => []]);
    }

    private function interpretation(string $question, string $kind, string $identifier): array
    {
        $document = $kind === 'document';
        $focus = ['topic' => $document ? 'documento' : 'ordine', 'identifiers' => [$identifier],
            'aspect' => $document ? 'source_text' : 'status', 'fields' => $document ? [] : ['status']];
        $deliverable = ['kind' => 'answer', 'quantity' => null, 'freshness' => $document ? 'source_context' : 'current'];
        $action = ['id' => 'source', 'tool' => $document ? 'search_knowledge_base' : 'get_order',
            'arguments_json' => json_encode($document ? ['query' => $identifier] : ['id' => $identifier], JSON_THROW_ON_ERROR),
            'depends_on' => [], 'purpose' => 'Read the requested source'];

        return ['language' => 'it', 'intent' => $question, 'action' => $document ? 'read_source' : 'research',
            'kb_queries' => [$identifier], 'mentions' => [['text' => $identifier, 'type' => 'identifier']],
            'references_previous_turn' => false, 'focus' => $focus,
            'subquestions' => [$focus + ['question' => $question, 'kb_queries' => [$identifier], 'context_mode' => 'new',
                'requires_research' => true, 'deliverable' => $deliverable]],
            'context_mode' => 'new', 'requires_research' => true, 'requires_composition' => false, 'follow_up_target' => 'sources',
            'deliverable' => $deliverable, 'resolved_references' => [], 'transition' => 'new', 'needs_clarification' => false,
            'clarification' => '', 'initial_plan' => ['decision' => 'tools', 'actions' => [$action]]];
    }

    private function document(): KnowledgeDocument
    {
        KbRetrievalProfile::create(['tenant_id' => 'acme', 'project_key' => 'orders', 'company_context' => 'Returns management']);
        $text = 'I resi sono accettati entro 30 giorni.';
        $hash = hash('sha256', $text);
        $doc = KnowledgeDocument::create(['tenant_id' => 'acme', 'project_key' => 'orders', 'source_type' => 'text',
            'title' => 'RET-01', 'source_path' => 'returns.txt', 'status' => 'active', 'document_hash' => $hash, 'version_hash' => $hash]);
        $doc->chunks()->create(['tenant_id' => 'acme', 'project_key' => 'orders', 'chunk_order' => 0, 'chunk_text' => $text, 'chunk_hash' => $hash]);

        return $doc;
    }

    private function route(): void
    {
        app(TenantContext::class)->set('acme');
        $connector = ApiConnector::create(['tenant_id' => 'acme', 'project_key' => 'orders', 'name' => 'ERP', 'is_active' => true]);
        $route = ApiRoute::create(['tenant_id' => 'acme', 'api_connector_id' => $connector->id, 'project_key' => 'orders',
            'name' => 'get_order', 'slug' => 'get_order', 'http_method' => 'GET', 'url' => 'https://93.184.216.34/orders',
            'mode' => 'tool', 'status' => 'active', 'endpoint_type' => 'list', 'items_path' => 'order',
            'identity_fields' => ['order_code'], 'tool_definition' => ['name' => 'get_order', 'description' => 'Read order fields from ERP',
                'input_schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string']], 'required' => ['id']]],
            'output_schema' => ['type' => 'object', 'properties' => ['order' => ['type' => 'array',
                'items' => ['type' => 'object', 'properties' => [
                    'order_code' => ['type' => 'string'], 'order_status' => ['type' => 'string', 'x-field' => 'status'],
                ]]]]]]);
        $route->parameters()->create(['tenant_id' => 'acme', 'name' => 'id', 'location' => 'query',
            'source' => 'llm', 'type' => 'string', 'required' => true, 'sort_order' => 0]);
    }

    private function providerReply(array $content): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response(['model' => 'fixture', 'choices' => [['message' => ['content' => json_encode($content, JSON_THROW_ON_ERROR)],
            'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 900, 'completion_tokens' => 200, 'total_tokens' => 1100]]);
    }

    private function toolReply(string $name, array $arguments): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response(['model' => 'fixture', 'choices' => [['message' => ['tool_calls' => [
            ['id' => 'fixture', 'type' => 'function', 'function' => ['name' => $name, 'arguments' => json_encode($arguments, JSON_THROW_ON_ERROR)]],
        ]], 'finish_reason' => 'tool_calls']]]);
    }
}
