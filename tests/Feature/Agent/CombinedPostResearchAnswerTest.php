<?php

declare(strict_types=1);

namespace Tests\Feature\Agent;

use App\Agent\AgentRunDeadline;
use App\Agent\Tools\AgentToolActionResult;
use App\Agent\Waves\AgentWaveExecutor;
use App\Ai\AiManager;
use App\Ai\AiResponse;
use App\Contracts\AgentRunHandler;
use App\Models\AgentDiagnosticSpan;
use App\Models\AgentRun;
use App\Models\Conversation;
use App\Models\KnowledgeDocument;
use App\Models\ProjectMembership;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class CombinedPostResearchAnswerTest extends TestCase
{
    use RefreshDatabase;

    private const QUESTION = 'Come apro il pannello inventario?';

    private const FACT = 'Il pannello inventario si apre dal menu Magazzino.';

    public static function scenarios(): array
    {
        return [
            'baseline' => ['off', ['plan', 'plan', 'answer']],
            'cited draft' => ['draft', ['plan', 'resolution']],
            'selective baseline' => ['off_selective', ['plan', 'plan', 'answer']],
            'cited draft with selective verification' => ['selective', ['plan', 'resolution']],
            'redelivery after saving a draft' => ['resume_draft', ['plan', 'resolution']],
            'additional wave' => ['tools', ['plan', 'resolution', 'plan', 'answer']],
            'malformed answer' => ['malformed', ['plan', 'resolution', 'plan', 'answer']],
            'interrupted reserved attempt' => ['resume_attempt', ['plan', 'plan', 'answer']],
            'document version changed' => ['version_changed', ['plan', 'resolution', 'answer']],
            'document access revoked' => ['revoked', ['plan', 'resolution', 'answer']],
        ];
    }

    #[DataProvider('scenarios')]
    public function test_worker_uses_the_combined_resolution_only_once(string $scenario, array $expected): void
    {
        Queue::fake();
        Http::preventStrayRequests();
        $selective = str_ends_with($scenario, 'selective');
        config(['queue.default' => 'redis', 'agent.waves.enabled' => true, 'reasoning.enabled' => true,
            'agent.waves.combined_post_research_answer' => ! str_starts_with($scenario, 'off'),
            'reasoning.selective_validation' => $selective, 'agent.grounding.enabled' => false, 'kb.investigation.enabled' => false,
            'agent.synthesis.model' => 'fixture-synthesis-model', 'ai.providers.openrouter.key' => 'fixture']);
        if ($selective) {
            Http::fake(function ($request) {
                $answers = [];
                foreach ($request['questions'] as $name => $criterion) {
                    if ($criterion['type'] === 'noul') {
                        $answers[$name] = ['type' => 'noul', 'noul' => .99];
                        continue;
                    }
                    $options = array_keys($criterion['criteria']);
                    $choice = $options[0];
                    $answers[$name] = ['type' => 'choice', 'choice' => $choice, 'confidence' => 1,
                        'probabilities' => array_replace(array_fill_keys($options, 0), [$choice => 1])];
                }

                return Http::response(['id' => 'decision', 'model' => 'fixture', 'answers' => $answers]);
            });
        }
        [$run, $document, $observation] = $this->fixture();

        $searches = $scenario === 'tools' ? ['initial', 'missing'] : ['initial'];
        $executor = Mockery::mock(AgentWaveExecutor::class);
        $executor->shouldReceive('run')->times(count($searches))->andReturnUsing(function (array $tasks) use (&$searches, $observation) {
            $id = array_shift($searches);
            $this->assertSame([$id], array_keys($tasks));

            return [$id => new AgentToolActionResult(['documents' => [$observation]], 0)];
        });
        $this->app->instance(AgentWaveExecutor::class, $executor);

        $calls = [];
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->times(count($expected))->andReturnUsing(function ($system, $messages, $options) use (&$calls, $scenario, $document) {
            $tool = $options['tool_choice']['function']['name'];
            $calls[] = Str::after($tool, 'submit_agent_');
            $input = json_decode($messages[0]['content'], true, flags: JSON_THROW_ON_ERROR);
            $first = count($calls) === 1;
            if ($tool === 'submit_agent_plan') {
                $payload = $first ? ['decision' => 'tools', 'actions' => [$this->action('initial', 'pannello inventario')]]
                    : ['decision' => 'answer', 'actions' => []];
            } elseif ($tool === 'submit_agent_resolution') {
                $this->assertSame('fixture-synthesis-model', $options['model']);
                $this->assertSame(['initial'], array_column($input['completed_actions'], 'id'));
                $this->assertSame($document->id, $input['evidence']['documents'][0]['document_id']);
                $payload = match ($scenario) {
                    'tools' => ['decision' => 'tools', 'actions' => [$this->action('missing', 'menu Magazzino')], 'answer' => null],
                    'malformed' => ['decision' => 'answer', 'actions' => [], 'answer' => ['claims' => []]],
                    default => ['decision' => 'answer', 'actions' => [], 'answer' => $this->draft($input)],
                };
            } else {
                if ($scenario === 'revoked') {
                    $this->assertSame([], $input['evidence']['documents']);
                }
                $payload = $this->draft($input);
            }

            return new AiResponse('', 'fake', 'fixture', toolCalls: [['name' => $tool, 'arguments' => $payload]]);
        });
        $this->app->instance(AiManager::class, $ai);

        $handler = app(AgentRunHandler::class);
        $deadline = app(AgentRunDeadline::class);
        $deliver = function () use ($handler, $deadline, $run): void {
            $deadline->within($run, now(), 120, fn () => $handler->handle($run->refresh()));
            $run->refresh();
        };
        $deliver();
        $this->assertSame(['plan'], $calls);
        if ($scenario === 'resume_attempt') {
            $run->update(['result_json' => [...$run->result_json, 'post_research_resolution' => ['status' => 'attempted']]]);
        }
        $deliver();

        if (in_array($scenario, ['draft', 'selective', 'resume_draft', 'version_changed', 'revoked'], true)) {
            $this->assertSame('draft', data_get($run->result_json, 'post_research_resolution.status'));
            $this->assertSame('ready', $run->sessionStage());
            if ($scenario === 'version_changed') {
                // A new document version can retain the same literal excerpt.
                $document->update(['version_hash' => hash('sha256', 'new version')]);
            } elseif ($scenario === 'revoked') {
                $document->update(['source_acl_enforced_at' => now()]);
            } elseif ($scenario === 'resume_draft') {
                $state = $run->result_json;
                $state['session_research']['state'] = 'active';
                $run->update(['result_json' => $state]);
                $deliver();
                $this->assertSame('ready', $run->sessionStage());
            }
        }

        for ($delivery = 0; $delivery < 4 && ! $run->isTerminal(); $delivery++) {
            $deliver();
        }
        $this->assertTrue($run->isTerminal(), json_encode([$calls, $run->status, $run->error_code]));
        $this->assertSame($expected, $calls);
        if ($scenario === 'malformed') {
            $provider = AgentDiagnosticSpan::query()->where('agent_run_id', $run->id)
                ->where('phase', 'provider.post_research_resolution')->sole();
            $attempt = AgentDiagnosticSpan::query()->findOrFail($provider->parent_span_id);
            $this->assertSame('completed', $provider->status);
            $this->assertSame('failed', $attempt->status);
            $this->assertSame('resolution_schema_mismatch', $attempt->metadata_json['submission_error']);
            $this->assertTrue($attempt->metadata_json['error_handled']);
        }
        $response = $run->result_json['response'];
        if ($scenario === 'revoked') {
            $this->assertSame([], $response['citations']);
            $this->assertStringNotContainsString(self::FACT, $response['answer']);
        } else {
            $this->assertSame('complete', $response['completeness']);
            $this->assertStringContainsString(self::FACT, $response['answer']);
            $this->assertSame([$document->id], array_column($response['citations'], 'document_id'));
            if ($selective) {
                $this->assertSame('satisfied', data_get($response, 'grounding.coverage_validation.tasks.0.status'));
            }
        }
        $this->assertArrayNotHasKey('post_research_resolution', $run->result_json);
    }

    private function fixture(): array
    {
        app(TenantContext::class)->set('acme');
        $user = User::create(['name' => 'Tester', 'email' => 'post-research@example.test', 'password' => 'password']);
        $this->actingAs($user);
        ProjectMembership::create(['tenant_id' => 'acme', 'project_key' => 'inventory', 'user_id' => $user->id, 'role' => 'member']);
        $chat = Conversation::create(['tenant_id' => 'acme', 'project_key' => 'inventory', 'user_id' => $user->id]);
        $message = $chat->messages()->create(['role' => 'user', 'content' => self::QUESTION]);
        $hash = hash('sha256', self::FACT);
        $doc = KnowledgeDocument::create(['tenant_id' => 'acme', 'project_key' => 'inventory', 'source_type' => 'text',
            'title' => 'Manuale inventario', 'source_path' => 'inventory.txt', 'status' => 'active', 'document_hash' => $hash, 'version_hash' => $hash]);
        $chunk = $doc->chunks()->create(['tenant_id' => 'acme', 'project_key' => 'inventory',
            'chunk_order' => 0, 'chunk_text' => self::FACT, 'chunk_hash' => $hash]);
        $observation = ['document_id' => $doc->id, 'title' => $doc->title, 'source_path' => $doc->source_path,
            'evidence' => [['chunk_id' => $chunk->id, 'content' => self::FACT, 'evidence_hash' => $hash, 'complete_source' => true]]];
        $focus = ['topic' => 'inventario', 'aspect' => 'procedura', 'fields' => [], 'identifiers' => []];
        $intent = ['available' => true, 'language' => 'it', 'intent' => self::QUESTION, 'action' => 'research', 'focus' => $focus,
            'requires_research' => true, 'subquestions' => [$focus + ['question' => self::QUESTION]], 'deliverable' => ['kind' => 'answer', 'quantity' => null, 'freshness' => 'source_context']];
        $run = AgentRun::create(['run_id' => Str::uuid()->toString(), 'tenant_id' => 'acme', 'project_key' => 'inventory',
            'channel' => 'chat', 'actor_type' => 'user', 'actor_id' => (string) $user->id, 'user_id' => $user->id,
            'conversation_id' => $chat->id, 'locale' => 'it-IT', 'timezone' => 'Europe/Rome', 'status' => AgentRun::STATUS_QUEUED,
            'input_json' => ['question' => self::QUESTION, 'user_message_id' => $message->id, 'session_evidence' => true, 'concurrent_session' => true],
            'result_json' => ['question_understanding' => $intent, 'session_research' => ['state' => 'active', 'collection_started' => true, 'baseline' => []]],
            'budget_json' => [], 'counters_json' => []]);

        return [$run, $doc, $observation];
    }

    private function action(string $id, string $query): array
    {
        return ['id' => $id, 'tool' => 'search_knowledge_base', 'arguments_json' => json_encode(['query' => $query], JSON_THROW_ON_ERROR),
            'depends_on' => [], 'purpose' => 'Consulta il manuale'];
    }

    private function draft(array $input): array
    {
        $doc = $input['evidence']['documents'][0] ?? null;
        $chunk = $doc['evidence'][0] ?? null;
        $source = isset($chunk['source_choice']) ? ['source_choice' => $chunk['source_choice']]
            : ['document_id' => $doc['document_id'] ?? null, 'evidence_hash' => $chunk['evidence_hash'] ?? null, 'tool_execution_id' => null];
        $claims = $chunk === null ? [] : [['text' => self::FACT, 'quote' => self::FACT, ...$source]];
        return ['completeness' => $claims === [] ? 'insufficient' : 'complete', 'claims' => $claims,
            'limitations' => [], 'requires_selection' => false, 'render_table' => false];
    }
}
