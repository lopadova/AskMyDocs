<?php

declare(strict_types=1);

namespace App\Agent;

use App\Agent\Capabilities\AgentCapabilitySnapshot;
use App\Agent\Debug\ProviderDiagnostics;
use App\Agent\Evidence\AgentEvidenceEnvelope;
use App\Agent\Planning\AgentPlan;
use App\Agent\Planning\AgentPlanner;
use App\Agent\Planning\AgentPlannerModeResolver;
use App\Agent\Planning\AgentPlanValidationException;
use App\Agent\Tools\AgentToolDefinition;
use App\Ai\AgentChatModelScope;
use App\Ai\AiResponse;
use App\Models\AgentRun;
use App\Models\KnowledgeDocument;
use App\Services\Chat\QuestionUnderstanding;
use App\Services\Widget\WidgetPiiMasker;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final readonly class AgentPostResearchResolution
{
    public function __construct(
        private AgentPlanner $planner,
        private AgentPlannerModeResolver $modes,
        private AgentAnswerSynthesizer $answers,
        private AgentRunControl $control,
        private WidgetPiiMasker $masker,
    ) {}

    public function resolve(AgentRun $run, AgentExecutionContext $context, string $question, ?string $turnContext,
        array $tools, AgentCapabilitySnapshot $snapshot, AgentEvidenceEnvelope $evidence, array $completed, int $depth, float $timeout): ?AgentPlan
    {
        if (! config('agent.waves.combined_post_research_answer', false)
            || ! $run->usesSessionEvidence() || $run->isConsoleContext() || ! $evidence->hasEvidence()) {
            return null;
        }

        if (app(AgentVerifiedResearch::class)->canCompose($run, new AgentLoopOutcome('answer', $evidence, $completed))) {
            return null;
        }

        $state = (array) $run->result_json;
        $understanding = (array) ($state['question_understanding'] ?? []);
        $intent = QuestionUnderstanding::fromArray($understanding);
        if (! $intent->available || $intent->needsClarification || $intent->requiresComposition
            || count($intent->subquestions) !== 1 || ($intent->deliverable['kind'] ?? null) !== 'answer'
            || ! $this->settled($state) || $this->modes->forContext($context) !== 'classic') {
            return null;
        }

        $outcome = new AgentLoopOutcome('answer', $evidence, $completed);
        if (isset($state['post_research_resolution'])) {
            return $this->restoreDraft($run, $outcome) !== null
                ? new AgentPlan('answer', [], new AgentProgress) : null;
        }

        if (! $this->firstUsefulWave($run, $evidence, $completed, $tools)) {
            return null;
        }
        $remaining = app(AgentRunDeadline::class)->activeRemaining($context);
        if ($remaining !== null) {
            $timeout = min($timeout, $remaining - max(5, (float) config('agent.finalization.provider_reserve_seconds', 10)));
        }
        if ($timeout < 3 || ($fingerprint = $this->fingerprint($run, $evidence)) === null
            || ! $this->reserve($run, $context)) {
            return null;
        }

        $readTools = array_filter($tools, static fn (AgentToolDefinition $tool): bool =>
            $tool->readOnly && ! ($tool->metadata['confirmation_required'] ?? false));
        $diagnostics = app(ProviderDiagnostics::class);
        $span = $diagnostics->begin($run, 'synthesis.attempt', [
            'operation' => 'post_research_resolution', 'attempt' => 1,
            'timeout_seconds' => (int) floor($timeout),
        ]);
        try {
            $contract = $this->planner->postResearchContract($context, $readTools, $snapshot, $depth);
            [$response, $payload] = app(AgentChatModelScope::class)->withinBudget($timeout,
                fn () => $this->answers->proposePostResearchResolution($question, $context, $outcome, $understanding, $turnContext, $run, $contract, $span));
            $plan = $this->planner->validatePostResearchPlan([
                'decision' => $payload['decision'], 'actions' => $payload['actions'],
            ], $question, $context, $tools, $evidence, $completed, $intent);
            if (array_diff(array_column($plan->actions, 'tool'), array_keys($readTools)) !== []) {
                throw new AgentAnswerSubmissionException('Combined submission selected a tool outside the read-only catalog.', 'resolution_tool_not_allowed');
            }
            if ($fingerprint !== $this->fingerprint($run, $evidence)) {
                $diagnostics->end($run, $span, ['reason' => 'source_versions_changed']);

                return null;
            }
            if ($plan->decision === 'answer') {
                $this->saveDraft($run, $fingerprint, $response, $payload['answer']);
            }
            $diagnostics->end($run, $span, ['reason' => $plan->decision === 'answer' ? 'draft_saved' : 'research_plan_accepted']);

            return $plan;
        } catch (\UnexpectedValueException|\JsonException|ConnectionException|RequestException|\Laravel\Ai\Exceptions\AiException $exception) {
            $diagnostics->failure($run, $span, $exception, ['error_handled' => true,
                ...$exception instanceof AgentPlanValidationException ? ['validation_code' => $exception->validationCode] : [],
            ]);
            Log::debug('agent.post_research_resolution.fallback', ['run_id' => $run->run_id, 'error_type' => $exception::class]);

            return null;
        } catch (\Throwable $exception) {
            $diagnostics->failure($run, $span, $exception);
            throw $exception;
        }
    }

    /** The caller supplies the envelope reauthorized by the answering worker. */
    public function restoreDraft(?AgentRun $run, AgentLoopOutcome $outcome): ?array
    {
        if (! config('agent.waves.combined_post_research_answer', false)
            || $run === null || $outcome->decision !== 'answer' || $outcome->stopReason !== null) {
            return null;
        }
        $saved = data_get($run->result_json, 'post_research_resolution');
        $provider = $saved['provider'] ?? null;
        if (($saved['status'] ?? null) !== 'draft' || ! is_array($saved['answer'] ?? null)
            || ! is_string($provider['name'] ?? null) || ! is_string($provider['model'] ?? null)
            || ! $this->settled((array) $run->result_json)
            || ($saved['fingerprint'] ?? '') !== $this->fingerprint($run, $outcome->evidence)) {
            return null;
        }
        $response = new AiResponse('', $provider['name'], $provider['model'], $provider['prompt_tokens'] ?? null,
            $provider['completion_tokens'] ?? null, $provider['total_tokens'] ?? null, $provider['finish_reason'] ?? null);

        return [$response, $saved['answer']];
    }

    private function settled(array $state): bool
    {
        return ! ($state['wave_dispatching'] ?? false) && empty($state['pending_api_tools'])
            && empty($state['wave_mcp_interactions']) && empty($state['wave_budget_confirmation'])
            && empty($state['pending_api_tool']) && empty($state['pact_session_pending']);
    }

    private function firstUsefulWave(AgentRun $run, AgentEvidenceEnvelope $evidence, array $completed, array $tools): bool
    {
        $waves = (array) data_get($run->result_json, 'waves', []);
        $latest = end($waves);
        if (($latest['status'] ?? null) !== 'completed') {
            return false;
        }
        $currentExecutions = array_column(array_filter($evidence->apiTools(),
            static fn (array $source): bool => ! ($source['historical_context'] ?? false)
                && ($tools[$source['tool'] ?? '']->readOnly ?? false)), 'execution_id');
        $knowledge = array_column(array_filter($completed, static fn (array $action): bool =>
            ($action['status'] ?? null) === 'completed' && ($action['kind'] ?? null) === 'knowledge'
            && ! empty($action['result']['documents'])), 'id', 'execution_id');
        $useful = array_column(array_filter($completed, static fn (array $action): bool =>
            ($action['status'] ?? null) === 'completed'
            && in_array($action['execution_id'] ?? null, $currentExecutions, true)), 'id');
        if ($knowledge !== []) {
            $authorized = $this->documentPassages($evidence->documents());
            // The execution keeps the passages adopted by this wave. The
            // planner history may also contain earlier passages from the same file.
            foreach ($run->toolExecutions()->whereIntegerInRaw('id', array_keys($knowledge))->where('status', 'completed')
                ->get(['id', 'result_meta_json']) as $execution) {
                if (array_intersect_key($authorized, $this->documentPassages(data_get($execution->result_meta_json, 'result.documents', []))) !== []) {
                    $useful[] = $knowledge[$execution->id];
                }
            }
        }
        foreach ($waves as $wave) {
            if (($wave['status'] ?? null) === 'completed' && array_intersect($wave['actions'], $useful) !== []) {
                return $wave['id'] === $latest['id'];
            }
        }

        return false;
    }

    private function documentPassages(array $documents): array
    {
        $passages = [];
        foreach ($documents as $document) {
            foreach ($document['evidence'] ?? [] as $chunk) {
                if (isset($document['document_id'], $chunk['chunk_id'], $chunk['evidence_hash'])) {
                    $passages[$document['document_id'].':'.$chunk['chunk_id'].':'.$chunk['evidence_hash']] = true;
                }
            }
        }

        return $passages;
    }

    private function reserve(AgentRun $run, AgentExecutionContext $context): bool
    {
        return DB::transaction(function () use ($run, $context): bool {
            $locked = AgentRun::query()->forTenant($run->tenant_id)->lockForUpdate()->findOrFail($run->id);
            $context->assertMatches($locked);
            $this->control->ensureActive($locked);
            $state = (array) $locked->result_json;
            if (isset($state['post_research_resolution']) || ! $this->settled($state)) {
                return false;
            }
            $locked->forceFill(['result_json' => [...$state, 'post_research_resolution' => ['status' => 'attempted']]])->save();
            $run->refresh();

            return true;
        });
    }

    private function saveDraft(AgentRun $run, string $fingerprint, AiResponse $response, array $answer): void
    {
        DB::transaction(function () use ($run, $fingerprint, $response, $answer): void {
            $locked = AgentRun::query()->forTenant($run->tenant_id)->lockForUpdate()->findOrFail($run->id);
            $this->control->ensureActive($locked);
            $state = (array) $locked->result_json;
            $state['post_research_resolution'] = ['status' => 'draft', 'fingerprint' => $fingerprint,
                'answer' => $this->masker->maskArray($answer), 'provider' => ['name' => $response->provider, 'model' => $response->model,
                    'prompt_tokens' => $response->promptTokens, 'completion_tokens' => $response->completionTokens,
                    'total_tokens' => $response->totalTokens, 'finish_reason' => $response->finishReason]];
            $locked->forceFill(['result_json' => $state])->save();
            $run->refresh();
        });
    }

    private function fingerprint(AgentRun $run, AgentEvidenceEnvelope $evidence): ?string
    {
        if (! $evidence->hasEvidence()) {
            return null;
        }
        $ids = array_values(array_unique(array_column($evidence->documents(), 'document_id')));
        $versions = $ids === [] ? [] : KnowledgeDocument::query()->forTenant($run->tenant_id)
            ->when($run->project_key !== null, fn ($query) => $query->where('project_key', $run->project_key))
            ->whereIntegerInRaw('id', $ids)->orderBy('id')
            ->get(['id', 'version_hash', 'updated_at'])->map->getAttributes()->all();
        if (count($versions) !== count($ids)) {
            return null;
        }

        return hash('sha256', json_encode($this->sortKeys([
            'versions' => $versions, 'documents' => $evidence->documents(), 'api_tools' => $evidence->apiTools(),
            'question' => data_get($run->input_json, 'question'), 'intent' => data_get($run->result_json, 'question_understanding'),
            'gap' => data_get($run->result_json, 'session_context_gap'),
        ]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function sortKeys(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data);
        }

        return array_map(fn ($value) => is_array($value) ? $this->sortKeys($value) : $value, $data);
    }
}
