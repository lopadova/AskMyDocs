<?php

declare(strict_types=1);

namespace App\Agent\Debug;

use App\Agent\AgentAnswerSubmissionException;
use App\Ai\AiResponse;
use App\Decisions\DecisionResult;
use App\Models\AgentRun;
use App\Support\TenantContext;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Throwable;

/** Optional technical tracing; it must never change a provider call or its exception. */
final class ProviderDiagnostics
{
    public function resolve(?string $runId, ?string $tenantId = null): ?AgentRun
    {
        if ($runId === null) {
            return null;
        }
        try {
            return AgentRun::query()->forTenant($tenantId ?? app(TenantContext::class)->current())
                ->where('run_id', $runId)->first();
        } catch (Throwable) {
            return null;
        }
    }

    public function measure(?AgentRun $run, string $phase, callable $call, array $metadata = [], ?string $parentSpanId = null): mixed
    {
        if ($run === null) {
            return $call();
        }
        $span = $this->begin($run, $phase, $metadata, $parentSpanId);
        try {
            $result = $call();
        } catch (Throwable $exception) {
            $this->failure($run, $span, $exception, $metadata);
            throw $exception;
        }
        if ($result instanceof AiResponse) {
            $metadata = [...$metadata, 'provider' => $result->provider, 'model' => $result->model];
            if (in_array($phase, ['provider.synthesis', 'provider.post_research_resolution'], true)) {
                $metadata = [...$metadata, ...$this->responseMetadata($result)];
            }
        } elseif ($result instanceof DecisionResult) {
            $metadata = [...$metadata, 'model' => $result->model, 'result_count' => count($result->answers)];
        }
        $this->end($run, $span, $metadata);
        return $result;
    }

    public function end(?AgentRun $run, ?string $span, array $metadata = []): void
    {
        if ($run === null) {
            return;
        }
        try {
            app(RunDiagnostics::class)->end($run, $span, 'completed', $metadata);
        } catch (Throwable) {
        }
    }

    public function failure(?AgentRun $run, ?string $span, Throwable $exception, array $metadata = []): void
    {
        if ($run === null) {
            return;
        }
        try {
            if ($exception instanceof AgentAnswerSubmissionException) {
                $metadata = [...$metadata, ...$exception->diagnostics()];
            } elseif ($exception instanceof ConnectionException) {
                $previous = $exception->getPrevious();
                $errno = $previous instanceof ConnectException ? ($previous->getHandlerContext()['errno'] ?? null) : null;
                $metadata['provider_error'] = $errno === 28 ? 'transport_timeout' : 'connection_error';
                if (is_int($errno)) {
                    $metadata['curl_errno'] = $errno;
                }
            } elseif ($exception instanceof RequestException) {
                $metadata['provider_error'] = 'http_error';
                $metadata['http_status'] = $exception->response->status();
            }
            app(RunDiagnostics::class)->failure($run, $span, $exception, $metadata);
        } catch (Throwable) {
        }
    }

    private function responseMetadata(AiResponse $response): array
    {
        $reason = $response->finishReason === null ? null : strtolower($response->finishReason);
        $knownReasons = ['stop', 'length', 'tool_calls', 'function_call', 'content_filter', 'error', 'cancelled',
            'end_turn', 'max_tokens', 'tool_use', 'stop_sequence', 'pause_turn', 'refusal', 'model_context_window_exceeded',
            'safety', 'recitation', 'language', 'other', 'blocklist', 'prohibited_content', 'spii', 'malformed_function_call',
            'unexpected_tool_call', 'too_many_tool_calls', 'image_safety', 'image_prohibited_content', 'image_other', 'no_image',
            'finish_reason_unspecified'];

        return [
            'finish_reason' => $reason === null || in_array($reason, $knownReasons, true) ? $reason : 'unrecognized',
            'prompt_tokens' => $response->promptTokens,
            'completion_tokens' => $response->completionTokens,
            'total_tokens' => $response->totalTokens,
            'response_content_bytes' => strlen($response->content),
            'response_tool_call_count' => count($response->toolCalls),
        ];
    }

    public function decisionMetadata(string $operation): array
    {
        $name = (string) config('decisions.default', 'jev');
        return array_filter([
            'operation' => $operation, 'wait_for' => 'provider_response',
            'model' => config("decisions.models.{$name}.model"),
            'timeout_seconds' => config("decisions.models.{$name}.timeout"),
            'error_handled' => true,
        ], static fn ($value) => $value !== null);
    }

    public function begin(?AgentRun $run, string $phase, array $metadata = [], ?string $parentSpanId = null): ?string
    {
        if ($run === null) {
            return null;
        }
        try {
            return app(RunDiagnostics::class)->begin($run, $phase, $metadata, $parentSpanId);
        } catch (Throwable) {
            return null;
        }
    }
}
