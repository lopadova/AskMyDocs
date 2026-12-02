<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use App\Agent\AgentAnswerPresenter;
use App\Agent\AgentAnswerSubmissionException;
use App\Agent\AgentAnswerSynthesizer;
use App\Agent\AgentExecutionContext;
use App\Agent\AgentLoopOutcome;
use App\Agent\AgentRunCancelledException;
use App\Agent\Artifacts\AgentTableArtifactFactory;
use App\Agent\Debug\ProviderDiagnostics;
use App\Agent\Debug\RunDiagnosticSnapshot;
use App\Agent\Evidence\AgentEvidenceFactory;
use App\Agent\Grounding\AgentClaimGroundingValidator;
use App\Agent\Grounding\DecisionOnce;
use App\Ai\AiManager;
use App\Ai\AiResponse;
use App\Models\AgentDiagnosticSpan;
use App\Models\AgentRun;
use App\Services\Widget\WidgetPiiMasker;
use App\Support\TenantContext;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

final class ProviderDiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        app(TenantContext::class)->set('default');
    }

    public function test_provider_request_is_open_during_callback_and_records_only_technical_response_metadata(): void
    {
        $run = $this->runFixture();
        $response = new AiResponse('Private document body', 'fake', 'fake-model', finishReason: 'private-reason',
            toolCalls: [['arguments' => ['token' => 'private-token']]]);
        $result = app(ProviderDiagnostics::class)->measure($run, 'provider.synthesis', function () use ($run, $response) {
            $span = AgentDiagnosticSpan::query()->where('agent_run_id', $run->id)->sole();
            $this->assertSame('started', $span->status);
            $this->assertNull($span->ended_at);
            $this->assertSame('provider_response', $span->metadata_json['wait_for']);
            return $response;
        }, ['operation' => 'structured_draft', 'wait_for' => 'provider_response', 'payload' => ['password' => 'private-password']]);

        $this->assertSame($response, $result);
        $span = AgentDiagnosticSpan::query()->where('agent_run_id', $run->id)->sole();
        $this->assertSame('completed', $span->status);
        $this->assertSame('fake', $span->metadata_json['provider']);
        $this->assertSame('fake-model', $span->metadata_json['model']);
        $this->assertSame(21, $span->metadata_json['response_content_bytes']);
        $this->assertSame(1, $span->metadata_json['response_tool_call_count']);
        $this->assertSame('unrecognized', $span->metadata_json['finish_reason']);
        $this->assertNotNull($span->duration_ms);
        $this->assertStringNotContainsString('private', json_encode($span->toArray()));
        $this->assertStringNotContainsString('Private document body', json_encode($span->toArray()));
    }

    public function test_structured_submission_retry_records_parsing_failure_separately_from_provider_completion(): void
    {
        $run = $this->runFixture();
        $ai = Mockery::mock(AiManager::class);
        $incomplete = '{"claims":[{"text":"private-fact"';
        $ai->shouldReceive('chatWithHistory')->once()->andReturn(new AiResponse('', 'fake', 'fake-model', 100, 8, 108, 'length',
            toolCalls: [['name' => 'submit_agent_answer', 'arguments' => $incomplete]]));
        $ai->shouldReceive('chatWithHistory')->once()->andReturn(new AiResponse('', 'fake', 'fake-model',
            toolCalls: [['name' => 'submit_agent_answer', 'arguments' => ['claims' => []]]]));
        $synthesizer = new AgentAnswerSynthesizer($ai, app(WidgetPiiMasker::class), app(AgentTableArtifactFactory::class), app(AgentClaimGroundingValidator::class));
        [, $payload] = (new \ReflectionMethod($synthesizer, 'structuredDraft'))->invoke($synthesizer,
            'Private question', $this->context(), new AgentLoopOutcome('answer', app(AgentEvidenceFactory::class)->empty(), []),
            null, null, null, false, $run);

        $this->assertSame(['claims' => []], $payload);
        $attempts = AgentDiagnosticSpan::query()->where('agent_run_id', $run->id)->where('phase', 'synthesis.attempt')->get()
            ->keyBy(fn ($span) => $span->metadata_json['attempt']);
        $this->assertSame('failed', $attempts[1]->status);
        $this->assertTrue($attempts[1]->metadata_json['error_handled']);
        $this->assertSame(AgentAnswerSubmissionException::class, $attempts[1]->metadata_json['error_class']);
        $this->assertSame('completed', $attempts[2]->status);
        $providers = AgentDiagnosticSpan::query()->where('phase', 'provider.synthesis')->where('status', 'completed')->get();
        $this->assertCount(2, $providers);
        foreach ($providers as $provider) {
            $this->assertSame($attempts[$provider->metadata_json['attempt']]->id, $provider->parent_span_id);
        }
        $snapshot = app(RunDiagnosticSnapshot::class)->build($run, now(), collect([$run]));
        $export = collect($snapshot['spans'])->keyBy('id');
        $failed = $export[$attempts[1]->id]['metadata'];
        $this->assertSame('invalid_json', $failed['submission_error']);
        $this->assertSame('tool_arguments', $failed['submission_source']);
        $this->assertSame('object_prefix', $failed['submission_shape']);
        $this->assertSame(strlen($incomplete), $failed['submission_bytes']);
        $this->assertSame(JSON_ERROR_SYNTAX, $failed['json_error_code']);
        $provider = $export[$providers->firstWhere('parent_span_id', $attempts[1]->id)->id]['metadata'];
        $this->assertSame('length', $provider['finish_reason']);
        $this->assertSame(100, $provider['prompt_tokens']);
        $this->assertSame(8, $provider['completion_tokens']);
        $this->assertSame(108, $provider['total_tokens']);
        $this->assertStringNotContainsString('Private question', json_encode($snapshot));
        $this->assertStringNotContainsString('private-fact', json_encode($snapshot));
    }

    public function test_export_distinguishes_incomplete_submission_from_timeout_during_json_recovery(): void
    {
        config(['reasoning.selective_validation' => true]);
        $run = $this->runFixture();
        $evidence = app(AgentEvidenceFactory::class)->empty();
        $evidence->addDocument(['document_id' => 3, 'title' => 'Private title',
            'evidence' => [['chunk_id' => 5, 'content' => 'Private document body', 'evidence_hash' => hash('sha256', 'Private document body')]]]);
        $error = new ConnectionException('private-connection-message', 0,
            new ConnectException('private-transport-message', new Request('POST', 'https://example.test/?token=private-token'),
                null, ['errno' => 28]));
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->once()->andReturn(new AiResponse('', 'fake', 'fake-model', finishReason: 'tool_calls',
            toolCalls: [['name' => 'submit_agent_answer', 'arguments' => ['claims' => [], 'completeness' => 'complete']]]));
        $ai->shouldReceive('chatWithHistory')->once()->andThrow($error);
        $synthesizer = new AgentAnswerSynthesizer($ai, app(WidgetPiiMasker::class), app(AgentTableArtifactFactory::class), app(AgentClaimGroundingValidator::class));
        try {
            (new \ReflectionMethod($synthesizer, 'structuredDraft'))->invoke($synthesizer,
                'Private question', $this->context(), new AgentLoopOutcome('answer', $evidence, []),
                null, null, null, false, $run, false, true);
            $this->fail('Expected the original transport failure.');
        } catch (ConnectionException $caught) {
            $this->assertSame($error, $caught);
        }

        $snapshot = app(RunDiagnosticSnapshot::class)->build($run, now(), collect([$run]));
        $spans = collect($snapshot['spans']);
        $first = $spans->first(fn ($span) => $span['phase'] === 'synthesis.attempt' && $span['metadata']['attempt'] === 1)['metadata'];
        $this->assertSame('complete_without_claims', $first['submission_error']);
        $this->assertSame('complete', $first['completeness_state']);
        $this->assertSame(0, $first['claim_count']);
        $recovery = $spans->first(fn ($span) => ($span['metadata']['operation'] ?? null) === 'session_answer_json_recovery');
        $this->assertSame('failed', $recovery['status']);
        $this->assertSame(25, $recovery['metadata']['timeout_seconds']);
        $this->assertSame(4096, $recovery['metadata']['max_output_tokens']);
        $this->assertSame('transport_timeout', $recovery['metadata']['provider_error']);
        $this->assertSame(28, $recovery['metadata']['curl_errno']);
        $this->assertStringNotContainsString('private', strtolower(json_encode($snapshot)));
    }

    public function test_decision_failure_preserves_dispatch_guard_without_replaying_and_omits_exception_content(): void
    {
        $run = $this->runFixture();
        $exception = new \RuntimeException('Authorization: Bearer private-token', previous: new \RuntimeException('private-source'));
        $calls = 0;
        $call = function () use (&$calls, $exception) {
            $calls++;
            throw $exception;
        };
        try {
            app(DecisionOnce::class)->run($run->run_id, 'signature', $call, tenantId: 'default');
            $this->fail('Expected the original provider exception.');
        } catch (\RuntimeException $caught) {
            $this->assertSame($exception, $caught);
        }
        try {
            app(DecisionOnce::class)->run($run->run_id, 'signature', $call, tenantId: 'default');
            $this->fail('Expected the existing replay guard.');
        } catch (\RuntimeException $caught) {
            $this->assertStringContainsString('already dispatched', $caught->getMessage());
        }
        $this->assertSame(1, $calls);
        $this->assertSame('dispatched', $run->fresh()->result_json['focused_decision']['status']);
        $provider = AgentDiagnosticSpan::query()->where('phase', 'provider.decision')->sole();
        $this->assertSame('failed', $provider->status);
        $this->assertTrue($provider->metadata_json['error_handled']);
        $this->assertSame('failed', AgentDiagnosticSpan::query()->where('phase', 'validation.decision_dispatch')->sole()->status);
        $this->assertStringNotContainsString('private', json_encode(AgentDiagnosticSpan::all()->toArray()));
    }

    public function test_unexpected_synthesis_failure_is_logged_and_rethrown_without_a_new_retry(): void
    {
        $run = $this->runFixture();
        $exception = new \RuntimeException('private-source');
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->once()->andThrow($exception);
        $synthesizer = new AgentAnswerSynthesizer($ai, app(WidgetPiiMasker::class), app(AgentTableArtifactFactory::class), app(AgentClaimGroundingValidator::class));
        try {
            (new \ReflectionMethod($synthesizer, 'structuredDraft'))->invoke($synthesizer,
                'Private question', $this->context(), new AgentLoopOutcome('answer', app(AgentEvidenceFactory::class)->empty(), []),
                null, null, null, false, $run);
            $this->fail('Expected the original provider exception.');
        } catch (\RuntimeException $caught) {
            $this->assertSame($exception, $caught);
        }
        $attempt = AgentDiagnosticSpan::query()->where('phase', 'synthesis.attempt')->sole();
        $this->assertSame('failed', $attempt->status);
        $this->assertArrayNotHasKey('error_handled', $attempt->metadata_json);
        $this->assertSame('failed', AgentDiagnosticSpan::query()->where('phase', 'provider.synthesis')->sole()->status);
    }

    public function test_cancellation_is_recorded_without_converting_the_original_exception(): void
    {
        $run = $this->runFixture();
        $exception = new AgentRunCancelledException($run->run_id);
        try {
            app(ProviderDiagnostics::class)->measure($run, 'provider.synthesis', fn () => throw $exception);
            $this->fail('Expected cancellation.');
        } catch (AgentRunCancelledException $caught) {
            $this->assertSame($exception, $caught);
        }
        $span = AgentDiagnosticSpan::query()->where('phase', 'provider.synthesis')->sole();
        $this->assertSame('cancelled', $span->status);
        $this->assertSame('cancelled', $span->metadata_json['error_kind']);
    }

    public function test_presentation_failure_remains_a_safe_fallback_and_records_the_absorbed_provider_error(): void
    {
        $run = $this->runFixture();
        $ai = Mockery::mock(AiManager::class);
        $ai->shouldReceive('chatWithHistory')->once()->andThrow(new \RuntimeException('private-source'));
        $result = (new AgentAnswerPresenter($ai))->present('Question', $this->context(), [
            ['text' => 'Source-bound fact.', 'quote' => 'Source-bound fact.'],
        ], $run->run_id);

        $this->assertNull($result['paragraphs']);
        $this->assertSame('unavailable', $result['trace']['status']);
        $this->assertSame('failed', AgentDiagnosticSpan::query()->where('phase', 'presentation.attempt')->sole()->status);
        $provider = AgentDiagnosticSpan::query()->where('phase', 'provider.presentation')->sole();
        $this->assertSame('failed', $provider->status);
        $this->assertTrue($provider->metadata_json['error_handled']);
        $this->assertStringNotContainsString('private-source', json_encode(AgentDiagnosticSpan::all()->toArray()));
    }

    public function test_resolution_is_tenant_scoped_and_missing_diagnostic_storage_cannot_change_the_call_result(): void
    {
        $run = $this->runFixture();
        $diagnostics = app(ProviderDiagnostics::class);
        $this->assertNull($diagnostics->resolve($run->run_id, 'another-tenant'));
        $this->assertSame($run->id, $diagnostics->resolve($run->run_id, 'default')->id);
        Schema::drop('agent_diagnostic_spans');
        $this->assertSame('original-result', $diagnostics->measure($run, 'provider.synthesis', fn () => 'original-result'));
    }

    private function runFixture(): AgentRun
    {
        return AgentRun::create(['run_id' => (string) Str::uuid(), 'tenant_id' => 'default', 'project_key' => 'demo',
            'channel' => 'chat', 'actor_type' => 'user', 'actor_id' => '1', 'locale' => 'it', 'timezone' => 'UTC',
            'status' => 'running', 'input_json' => ['question' => 'Test']]);
    }

    private function context(): AgentExecutionContext
    {
        return new AgentExecutionContext('context-run', 'default', 'demo', 'chat', 'user', '1', 'it', 'UTC');
    }
}
