<?php

declare(strict_types=1);

namespace App\Agent\Waves;

use App\Agent\AgentEventPublisher;
use App\Agent\AgentExecutionContext;
use App\Agent\AgentLoopOutcome;
use App\Agent\AgentPostResearchResolution;
use App\Agent\AgentProgressiveOrders;
use App\Agent\AgentResearchProgress;
use App\Agent\AgentResearchResults;
use App\Agent\AgentRunControl;
use App\Agent\AgentRunDeadline;
use App\Agent\AgentTwoCallSearch;
use App\Agent\Budget\AgentBudgetTracker;
use App\Agent\Capabilities\AgentCapabilitySnapshot;
use App\Agent\Debug\RunDiagnostics;
use App\Agent\Evidence\AgentEvidenceAccess;
use App\Agent\Evidence\AgentEvidenceEnvelope;
use App\Agent\Evidence\AgentEvidenceFactory;
use App\Agent\Planning\AgentAmbiguousSelectionGuard;
use App\Agent\Planning\AgentArgumentResolver;
use App\Agent\Planning\AgentPlanningCoordinator;
use App\Agent\Planning\AgentPlan;
use App\Agent\Planning\AgentPlanParser;
use App\Agent\Planning\AgentPlanValidationException;
use App\Agent\Tools\AgentToolActionResult;
use App\Agent\Tools\AgentToolFailure;
use App\ApiTools\Models\ApiToolRun;
use App\ApiTools\ToolContinuation;
use App\Models\AgentRun;
use App\Services\Chat\Reasoning\PromptConversationContext;
use App\Services\Chat\Reasoning\ResearchFailure;
use App\Services\Widget\WidgetPiiMasker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** One planner owns every research wave; workers return observations, never plans. */
final class AgentWaveCoordinator
{
    public function __construct(
        private AgentPlanningCoordinator $planner,
        private AgentWaveExecutor $executor,
        private AgentEvidenceFactory $factory,
        private AgentEventPublisher $events,
        private AgentRunControl $control,
        private RunDiagnostics $diagnostics,
        private WidgetPiiMasker $masker,
    ) {}

    public function run(AgentRun $run, AgentExecutionContext $context, ?string $turnContext, array $tools, AgentCapabilitySnapshot $snapshot): AgentLoopOutcome
    {
        $evidence = $this->factory->empty();
        $evidence->import((array) data_get($run->result_json, 'evidence', []));
        $completed = (array) data_get($run->result_json, 'completed_actions', []);
        $results = (array) data_get($run->result_json, 'action_results', []);
        $budget = new AgentBudgetTracker($run);
        $sessionEvidence = $run->usesSessionEvidence();
        $orders = isset($run->result_json[AgentProgressiveOrders::STATE]) ? app(AgentProgressiveOrders::class) : null;
        if (data_get($run->result_json, 'wave_dispatching', false)
            && $this->recoverOpenWave($run, $evidence, $completed, $results, $budget)) {
            return new AgentLoopOutcome('waiting_api_tool', $evidence, $completed, 'api_tool_pending');
        }
        $question = (string) data_get($run->input_json, 'question');
        if (data_get($run->result_json, 'wave_mcp_interactions', []) !== []) {
            return $this->awaitInteractions($run, $evidence, $completed);
        }

        $confirmation = data_get($run->result_json, 'wave_budget_confirmation');
        if (is_string($confirmation)) return $this->awaitBudget($run, $evidence, $completed, $confirmation);

        while (true) {
            $this->control->ensureActive($run);
            // A missing profile is a configuration gate, not an empty search
            // that another query or a synthesis repair can resolve. Preserve
            // it across retries so the host's actionable message reaches chat.
            foreach ($completed as $entry) {
                if (! $sessionEvidence && ($entry['kind'] ?? null) === 'knowledge' && ($entry['status'] ?? null) === 'failed'
                    && (data_get($entry, 'failure.code') === 'retrieval_profile_required'
                        || data_get($entry, 'result.error') === 'retrieval_profile_required')) {
                    return new AgentLoopOutcome('answer', $evidence, $completed, 'retrieval_profile_required');
                }
            }
            $safe = $this->factory->empty();
            $safe->import(app(AgentEvidenceAccess::class)->current($run, $context, $evidence->jsonSerialize()));
            $evidence = $safe;
            // Historical action bodies are operational history only. Rebuild dependency
            // values exclusively from currently authorized observations.
            $results = [];
            foreach ($completed as &$entry) {
                $documentIds = array_column($entry['result']['documents'] ?? [], 'document_id');
                $entry['result'] = [];
                if (($entry['kind'] ?? null) === 'knowledge' && ($entry['status'] ?? null) === 'completed') {
                    $entry['result'] = $results[$entry['id']] = ['documents' => array_values(array_filter($evidence->documents(),
                        fn ($document) => in_array($document['document_id'] ?? null, $documentIds, true)))];
                }
                foreach ($evidence->apiTools() as $observation) {
                    if (isset($entry['execution_id']) && ($observation['execution_id'] ?? null) === $entry['execution_id']) {
                        $results[$entry['id']] = $observation['result'];
                        $entry['result'] = $observation['result'];
                    }
                }
            }
            unset($entry);
            $selection = data_get($run->input_json, 'selection.record');
            if (is_array($selection)) {
                $selected = array_intersect_key($selection, array_flip(['id', 'code', 'trackingCode', 'sku', 'orderNumber', 'customerCode', 'productCode']));
                $results['current_selection'] = $results['selected_row'] = $selected;
            }
            $this->checkpoint($run, $evidence, $completed, $results);
            $orderPlan = $orders?->plan($run, $tools, $completed);
            if ($orders !== null && $orderPlan === null) {
                return new AgentLoopOutcome('answer', $evidence, $completed, AgentProgressiveOrders::STATE);
            }
            if (isset($run->result_json['initial_plan']['two_call_kind'])
                && app(AgentTwoCallSearch::class)->afterWave($run, $context, $evidence, $completed)) {
                return new AgentLoopOutcome('answer', $evidence, $completed, AgentTwoCallSearch::STATE);
            }
            $waveCount = count($run->result_json['waves'] ?? []);
            if ($orders === null && $waveCount > 0) app(AgentTwoCallSearch::class)->beginFallback($run, 'ordinary_research_required');
            $fallbackSeconds = AgentTwoCallSearch::fallbackSeconds($run);
            $answerReserve = (float) config('agent.finalization.provider_reserve_seconds', 10) + 3;
            if ($fallbackSeconds !== null && ($waveCount >= 2 || $fallbackSeconds < $answerReserve)) {
                return new AgentLoopOutcome('answer', $evidence, $completed, 'bounded_research_finished');
            }
            $depths = $sessionEvidence ? $this->executionDepths($run) : [];
            $readPlan = $sessionEvidence ? $this->documentGapPlan($run, $tools, $evidence, $completed) : null;
            $initialPlan = $orderPlan ?? $readPlan ?? (data_get($run->result_json, 'initial_plan.status') === 'pending'
                ? $this->diagnostics->measure($run, 'planner.initial_plan', fn () => app(\App\Agent\Planning\AgentInitialPlanning::class)
                    ->consume($run, $context, $tools, $snapshot, $evidence), ['operation' => 'validate_combined_plan']) : null);
            $minimumWaveSeconds = min((float) config('agent.waves.timeout_seconds', 45),
                max(1, (float) config('agent.waves.minimum_dispatch_seconds', 5)));
            $planningSeconds = $orderPlan !== null ? 0 : ($sessionEvidence ? (float) config('agent.synthesis.request_timeout_seconds', 60)
                : ($initialPlan !== null ? 0 : max((float) config('agent.planner.time_reserve_seconds', 30),
                    (int) ($budget->snapshot()['last_planning_ms'] ?? 0) / 1000)));
            if ($fallbackSeconds !== null) {
                $planningSeconds = min($planningSeconds, max(1, $fallbackSeconds - $answerReserve));
            }
            // A useful observation must not be abandoned merely because the
            // planning estimate exceeds the remaining collection allowance.
            // Bound the actual requests (including correction) instead, still
            // leaving a useful wave and the existing answer reserve intact.
            if (! $sessionEvidence && $initialPlan === null) {
                $planningSeconds = min($planningSeconds, max(0, $this->researchTimeRemaining($run, $budget) - $minimumWaveSeconds));
                $minimumPlanningSeconds = min(5, max(1, (float) config('agent.planner.time_reserve_seconds', 30)));
                if ($planningSeconds < $minimumPlanningSeconds) {
                    $this->insufficientResearchTime($run, $budget, $minimumPlanningSeconds + $minimumWaveSeconds, 'research_planning');
                    return new AgentLoopOutcome('partial', $evidence, $completed, 'time_limit');
                }
            }
            if (! $sessionEvidence && $this->insufficientResearchTime($run, $budget, $planningSeconds + $minimumWaveSeconds, 'research_planning')) {
                return new AgentLoopOutcome('partial', $evidence, $completed, 'time_limit');
            }
            $iteration = $budget->beginIteration($planningSeconds + $minimumWaveSeconds);
            if (! $iteration->allowed()) return new AgentLoopOutcome('partial', $evidence, $completed, $iteration->reason);

            $this->events->publish($run, $completed === [] ? 'plan.created' : 'plan.updated', $completed === [] ? 'plan.created' : 'plan.updated');
            $plannerContext = $sessionEvidence ? PromptConversationContext::turn($turnContext, sourceEvidenceOnly: true) : $turnContext;
            $start = microtime(true);
            try {
                $combined = $initialPlan === null && $sessionEvidence && config('agent.waves.combined_post_research_answer', false)
                    ? app(AgentPostResearchResolution::class)->resolve($run, $context, $question, $turnContext,
                        $tools, $snapshot, $evidence, $completed, $budget->depthLevel(), $planningSeconds) : null;
                $plan = $initialPlan ?? $combined
                    ?? $this->diagnostics->measure($run, 'planner.decide', fn () => app(\App\Ai\AgentChatModelScope::class)->withinBudget($planningSeconds, fn () => $this->planner->decide(
                    $run, (int) $budget->snapshot()['iterations'], $question, $context, $tools, $snapshot, $evidence,
                    $this->history($completed, $depths), $results, json_encode([
                        'previous_context' => $plannerContext,
                        'question_understanding' => data_get($run->result_json, 'question_understanding'),
                        ...isset($run->result_json['session_context_gap']) ? ['session_context_gap' => $run->result_json['session_context_gap']] : [],
                        'previous_waves' => data_get($run->result_json, 'waves', []),
                    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))), ['wait_reason' => 'provider_response']);
                if (! $plan->shouldCallTools() && ! $evidence->hasEvidence() && $completed === [] && $sessionEvidence
                    && data_get($run->result_json, 'question_understanding.requires_research') === true) {
                    throw new AgentPlanValidationException('initial_observation_required', 'Research requires an initial observation.');
                }
            } catch (\Throwable $exception) {
                $minimumAfterFailure = $minimumWaveSeconds + min(5, max(1, (float) config('agent.planner.time_reserve_seconds', 30)));
                if (! $sessionEvidence && $this->insufficientResearchTime($run, $budget, $minimumAfterFailure, 'research_planning')) {
                    return new AgentLoopOutcome('partial', $evidence, $completed, 'time_limit');
                }
                $plan = $sessionEvidence && $exception instanceof \UnexpectedValueException && ! $evidence->hasEvidence()
                    ? $this->rejectedInitialPlanRecovery($run, $tools, $completed) : null;
                if ($plan === null) {
                    if (! $evidence->hasEvidence() && ! ($sessionEvidence && $exception instanceof \UnexpectedValueException)) {
                        throw $exception;
                    }
                    $evidence->addWarning('planner_recovery', 'agent_planner');
                    $this->checkpoint($run, $evidence, $completed, $results);
                    return new AgentLoopOutcome('partial', $evidence, $completed, 'planner_recovery');
                }
                $this->events->publish($run, 'plan.updated', data: ['operation' => 'initial_document_recovery',
                    'validation_code' => $exception instanceof AgentPlanValidationException ? $exception->validationCode : 'planner_output_invalid']);
            }
            if ($sessionEvidence && $plan->shouldCallTools() && ! $evidence->hasEvidence()
                && ! array_intersect(['search_knowledge_base', 'read_knowledge_context'], array_column($plan->actions, 'tool'))) {
                $plan = $this->rejectedInitialPlanRecovery($run, $tools, $completed, $plan) ?? $plan;
            }
            $budget->recordPlanningDuration((int) round((microtime(true) - $start) * 1000));
            $run->forceFill(['plan_json' => $plan->jsonSerialize()])->save();
            $this->events->publish($run, 'plan.ready', data: ['decision' => $plan->decision, 'actions' => count($plan->actions)]);
            if (! $plan->shouldCallTools()) return new AgentLoopOutcome($plan->decision, $evidence, $completed);
            $fallbackSeconds = AgentTwoCallSearch::fallbackSeconds($run);
            if ($fallbackSeconds !== null && $fallbackSeconds < $answerReserve + 3) {
                return new AgentLoopOutcome('answer', $evidence, $completed, 'bounded_research_finished');
            }

            // Planning can exceed its estimate. Check again before reserving calls
            // or creating executions, keeping the collected evidence for synthesis.
            if (! $sessionEvidence && $this->insufficientResearchTime($run, $budget, $minimumWaveSeconds, 'research_wave')) {
                return new AgentLoopOutcome('partial', $evidence, $completed, 'time_limit');
            }

            $waveId = (string) Str::uuid();
            $ready = $deferred = [];
            $confirmation = null;
            $depthLimited = false;
            $depthFloor = (int) ($run->result_json['session_research']['depth_floor'] ?? $run->result_json['session_context_gap']['depth_floor'] ?? 0);
            $alreadyObserved = 0;
            $deduplicateKnowledge = $sessionEvidence && $orders === null
                && data_get($run->input_json, 'web_text_turn')
                && config('agent.waves.intent_kb_dedup', true);
            $knowledgeScope = null;
            $intentDuplicates = [];
            if ($deduplicateKnowledge) {
                $deduplicator = app(AgentKnowledgeIntentDeduplicator::class);
                $knowledgeScope = $deduplicator->scope($run, $context);
                $intentDuplicates = $deduplicator->duplicates($run, $context, $plan, $knowledgeScope);
                $run->refresh();
                $this->control->ensureActive($run);
            }
            $requiredActionIds = array_merge(...array_map(fn ($candidate) => $candidate->dependsOn, $plan->actions));
            $finished = array_column($completed, null, 'id');
            foreach ($plan->actions as $action) {
                // Dependencies from THIS plan belong to a later common evaluation.
                $satisfied = array_keys(array_filter($finished, fn ($entry) => ($entry['status'] ?? null) === 'completed'));
                if (array_diff($action->dependsOn, [...$satisfied, 'current_selection', 'selected_row']) !== []) {
                    $deferred[] = $action->id;
                    continue;
                }
                $tool = $tools[$action->tool];
                $depth = 1 + max([$depthFloor, ...array_map(fn (string $parent): int => $depths[$parent] ?? 0, $action->dependsOn)]);
                if ($sessionEvidence && $depth > $budget->depthLevel()) {
                    $depthLimited = true;
                    $this->skipped($run, $action, $tool, 'dependency_depth_limit', $completed);
                    $evidence->addWarning('dependency_depth_limit', $tool->name);
                    continue;
                }
                try {
                    $arguments = app(AgentArgumentResolver::class)->resolve($action->arguments, $results);
                } catch (\Throwable) {
                    $this->skipped($run, $action, $tool, 'dependency_resolution_failed', $completed);
                    continue;
                }
                if ($tool->name === 'read_knowledge_context' && isset($arguments['document_id'])) {
                    $arguments['cursor'] = max(0, (int) ($arguments['cursor'] ?? 0));
                    $arguments['limit'] = max(1, min(3, (int) ($arguments['limit'] ?? 1)));
                    if ($this->alreadyReadPage($evidence, $arguments)) {
                        $alreadyObserved++;
                        $this->skipped($run, $action, $tool, 'duplicate_call_avoided', $completed);
                        continue;
                    }
                }
                if (isset($intentDuplicates[$action->id])) {
                    $representative = $intentDuplicates[$action->id];
                    // Only skip if the representative was admitted to this wave
                    // or is a durable prior completed execution.
                    if (isset($ready[$representative]) || str_starts_with($representative, '@execution:')) {
                        $this->skipped($run, $action, $tool, 'duplicate_knowledge_intent', $completed);
                        $alreadyObserved++;
                        continue;
                    }
                }
                $signature = $this->signature($arguments);
                // A knowledge action with its own downstream consumer cannot
                // disappear even when its query matches another action.
                $canDeduplicate = $tool->name !== 'search_knowledge_base' || (! $deduplicateKnowledge && $action->dependsOn === []
                    && ! in_array($action->id, $requiredActionIds, true));
                // Deduplicate independent siblings before creating any execution.
                foreach ($canDeduplicate ? $ready : [] as $sibling) {
                    if ($sibling['tool']->name === $tool->name && $this->signature($sibling['arguments']) === $signature) {
                        $this->skipped($run, $action, $tool, 'duplicate_call_avoided', $completed);
                        continue 2;
                    }
                }
                $duplicate = false;
                foreach ($completed as $previous) {
                    if (! $canDeduplicate) {
                        // Preserve the no-retry rule for a terminal failed
                        // attempt without equating different successful intents.
                        if ($knowledgeScope === null || $tool->name !== 'search_knowledge_base'
                            || ($previous['failure']['retryable'] ?? null) !== false
                            || ! $run->toolExecutions()->whereKey($previous['execution_id'] ?? 0)
                                ->where('result_meta_json->knowledge_scope', $knowledgeScope)
                                ->where('result_meta_json->knowledge_purpose', $this->masker->maskString($action->purpose))->exists()) continue;
                    }
                    if (($previous['tool'] ?? null) === $tool->name && ($previous['arguments_hash'] ?? null) === $signature
                        && (($previous['status'] ?? null) === 'completed' || ($previous['failure']['retryable'] ?? null) === false)) {
                        $duplicate = true;
                        $observed = $results[$previous['id']] ?? [];
                        if (($previous['status'] ?? null) === 'completed'
                            && ($tool->kind === 'knowledge' ? ($observed['documents'] ?? []) : $observed) !== []) {
                            $alreadyObserved++;
                        }
                        break;
                    }
                }
                if ($duplicate) {
                    $this->skipped($run, $action, $tool, 'duplicate_call_avoided', $completed);
                    continue;
                }
                $knownDocumentRead = $tool->name === 'read_knowledge_context' && isset($arguments['document_id'])
                    && in_array((int) $arguments['document_id'], array_column([...$evidence->documents(), ...$evidence->documentCoordinates()], 'document_id'), true);
                if (! $knownDocumentRead && app(AgentAmbiguousSelectionGuard::class)->blocks($evidence->apiTools(), $arguments,
                    is_array(data_get($run->input_json, 'selection')) ? data_get($run->input_json, 'selection') : null)) {
                    $this->skipped($run, $action, $tool, 'ambiguous_selection_required', $completed);
                    continue;
                }
                $decision = $budget->reserve($tool, $arguments, $tool->physicalLikely);
                if (! $decision->allowed()) {
                    if ($decision->requiresConfirmation()) $confirmation = $decision->reason;
                    // Finish the other ready observations; the next common decision sees
                    // which action hit the shared budget rather than losing its siblings.
                    $this->skipped($run, $action, $tool, $decision->reason ?? 'budget_limit', $completed);
                    continue;
                }
                $ready[$action->id] = ['action' => $action, 'tool' => $tool, 'arguments' => $arguments, 'dependency_depth' => $depth,
                    'argument_bindings' => app(\App\Agent\Evidence\ToolResultLineage::class)->capture(
                        $action->arguments, $arguments, $completed, $evidence->jsonSerialize())];
            }
            foreach ($plan->rejectedActions as $action) {
                $this->skipped($run, $action, $tools[$action->tool], $plan->rejectionCode($action), $completed);
            }
            if ($ready === []) {
                $this->checkpoint($run, $evidence, $completed, $results);
                if ($confirmation !== null) return $this->awaitBudget($run, $evidence, $completed, $confirmation);
                if ($sessionEvidence && $alreadyObserved === count($plan->actions) && $plan->rejectedActions === [] && $evidence->hasEvidence()) {
                    return new AgentLoopOutcome('answer', $evidence, $completed, 'lookups_already_observed');
                }
                return new AgentLoopOutcome('partial', $evidence, $completed, $depthLimited ? 'dependency_depth_limit' : 'no_runnable_actions');
            }

            // Divide the physical allowance BEFORE dispatch: isolated workers cannot
            // each spend the parent's full quota or overwrite its counters.
            $state = $budget->snapshot();
            $remaining = max(0, (int) $state['physical_hard'] - (int) $state['physical_calls']);
            $remoteCount = count(array_filter($ready, fn ($item) => ! in_array($item['tool']->kind, ['knowledge', 'catalog'], true)));
            $remoteIndex = 0;
            $tasks = [];
            foreach ($ready as $id => &$item) {
                $remote = ! in_array($item['tool']->kind, ['knowledge', 'catalog'], true);
                $quota = $remote ? intdiv($remaining, $remoteCount) + ($remoteIndex++ < $remaining % $remoteCount ? 1 : 0) : 0;
                if ($orders !== null) {
                    $quota = min($quota, 1 + max(0, (int) config('connector-api.defaults.retry_times', 2)));
                }
                if ($remote && $quota === 0) {
                    $confirmation = 'physical_hard_limit';
                    $this->skipped($run, $item['action'], $item['tool'], $confirmation, $completed);
                    unset($ready[$id]);
                    continue;
                }
                $item['quota'] = $quota;
                $item['execution'] = $run->toolExecutions()->create([
                    'logical_index' => (int) $run->toolExecutions()->max('logical_index') + 1,
                    'tool_name' => $item['tool']->name, 'tool_kind' => $item['tool']->kind,
                    'api_route_id' => $item['tool']->kind === 'api' && is_int($item['tool']->executorReference) ? $item['tool']->executorReference : null,
                    'status' => 'running', 'depends_on_json' => $item['action']->dependsOn,
                    'result_meta_json' => ['action_id' => $id, 'wave_id' => $waveId, 'physical_quota' => $quota, 'arguments_hash' => $this->signature($item['arguments']),
                        ...$sessionEvidence ? ['dependency_depth' => $item['dependency_depth']] : [],
                        'argument_bindings' => $item['argument_bindings'],
                        ...$knowledgeScope !== null && $item['tool']->name === 'search_knowledge_base' ? ['knowledge_scope' => $knowledgeScope,
                            'knowledge_purpose' => $this->masker->maskString($item['action']->purpose)] : []],
                    'arguments_json' => $this->masker->maskArray($item['arguments']) ?? [], 'started_at' => now(),
                ]);
                $payload = ['run_id' => $run->id, 'context' => $context->jsonSerialize(), 'tool' => $item['tool'],
                    'arguments' => $item['arguments'], 'physical_quota' => $quota,
                    'wave_id' => $waveId, 'action_id' => $id, 'execution_id' => $item['execution']->id, 'purpose' => $item['action']->purpose];
                $tasks[$id] = static fn () => app(AgentWaveTask::class)->execute($payload);
                $this->events->publish($run, 'tool.started', $orders === null ? 'tool.started' : null,
                    $orders === null ? ['tool' => $item['tool']->displayName] : [],
                    ['action_id' => $id, 'wave_id' => $waveId, 'execution_id' => $item['execution']->id, 'purpose' => $item['action']->purpose]
                    + ($orders === null ? ['tool' => $item['tool']->name] + AgentResearchProgress::toolDetails($item['tool']) : ['tool_kind' => $item['tool']->kind]));
            }
            unset($item);
            $this->checkpoint($run, $evidence, $completed, $results);
            $wave = ['id' => $waveId, 'status' => 'running', 'actions' => array_keys($ready), 'deferred_actions' => $deferred];
            $this->saveWave($run, $wave);
            DB::transaction(function () use ($run): void {
                $locked = AgentRun::query()->forTenant($run->tenant_id)->lockForUpdate()->findOrFail($run->id);
                $this->control->ensureActive($locked);
                $locked->forceFill(['result_json' => [...(array) $locked->result_json, 'wave_dispatching' => true]])->save();
            });
            $this->events->publish($run, 'wave.started', data: $wave);
            $started = microtime(true);
            $waveTimeout = $sessionEvidence ? null : min((float) config('agent.waves.timeout_seconds', 45), $this->researchTimeRemaining($run, $budget));
            if ($fallbackSeconds !== null) $waveTimeout = min($waveTimeout ?? INF, $fallbackSeconds - $answerReserve);
            if ($orders !== null) {
                $waveTimeout = app(AgentRunDeadline::class)->remaining($run);
            }
            $pending = $interactions = $adopted = [];
            $adopt = function (string $id, mixed $observation) use ($run, $ready, $started, $waveId, $budget, $orders,
                &$adopted, &$pending, &$evidence, &$completed, &$results, &$interactions, &$confirmation): void {
                $item = $ready[$id];
                $adopted[$id] = true;
                if (! $observation instanceof AgentToolActionResult) {
                    // The process may have registered a durable tool before its transport failed.
                    $toolRunId = $this->registeredTools($run)[$item['execution']->id] ?? null;
                    if ($toolRunId !== null) {
                        $pending[] = [$toolRunId, $item];

                        return;
                    }
                    // A dead process may have sent its request already: charge its
                    // reserved allowance conservatively instead of permitting overspend.
                    $code = $observation instanceof ResearchFailure && str_contains($observation->reason, 'timeout') ? 'wave_timeout' : 'wave_task_failed';
                    $observation = new AgentToolActionResult(['error' => $code], $item['quota'], false, $code);
                }
                if (is_string($observation->body['_api_tool_pending'] ?? null)) {
                    $pending[] = [$observation->body['_api_tool_pending'], $item];
                    return;
                }
                DB::transaction(function () use ($run, $item, $id, $observation, $started, $waveId, $budget,
                    &$evidence, &$completed, &$results, &$interactions, &$confirmation, $orders): void {
                    // Serialize result adoption with cancellation/queue failure. A child
                    // returning after terminal cleanup cannot resurrect its execution.
                    $locked = AgentRun::query()->forTenant($run->tenant_id)->whereKey($run->id)->lockForUpdate()->firstOrFail();
                    $this->control->ensureActive($locked);
                    $execution = $locked->toolExecutions()->whereKey($item['execution']->id)->firstOrFail();
                    if ($execution->status !== 'running') return;
                    $tool = $item['tool'];
                    $body = $this->masker->maskArray($observation->body) ?? [];
                    $execution->forceFill([
                        'status' => $observation->successful() ? 'completed' : 'failed',
                        'result_meta_json' => [...(array) $execution->result_meta_json, 'result' => $body, 'complete' => $observation->complete, 'stop_reason' => $observation->stopReason, 'stats' => $observation->stats],
                        'error_code' => $observation->successful() ? null : ($observation->stopReason ?? 'tool_error'),
                        'physical_request_count' => $observation->physicalRequests,
                        'latency_ms' => (int) ($observation->stats['wave_latency_ms'] ?? round((microtime(true) - $started) * 1000)), 'completed_at' => now(),
                    ])->save();
                    $before = $evidence->byteSize();
                    if ($tool->name === 'read_knowledge_context') $evidence->import(['documents' => $body['documents'] ?? []]);
                    if ($tool->kind === 'knowledge') {
                        $evidence->import(['documents' => $body['documents'] ?? [], 'document_coordinates' => $body['document_coordinates'] ?? []]);
                        $budget->recordKnowledgeSearchResult($evidence->byteSize() > $before);
                    } else {
                        $evidence->addToolResult($tool, $item['arguments'], $observation->body, $execution->id, $item['argument_bindings']);
                    }
                    $budget->recordResult($observation->physicalRequests, max(0, $evidence->byteSize() - $before), $observation->successful());
                    if (! $observation->complete) $evidence->addWarning($observation->stopReason ?? 'incomplete', $tool->name);
                    $completed[] = ['id' => $id, 'execution_id' => $execution->id, 'tool' => $tool->name, 'kind' => $tool->kind,
                        'purpose' => $item['action']->purpose, 'status' => $observation->successful() ? 'completed' : 'failed',
                        'result' => $body, 'arguments_hash' => $this->signature($item['arguments']),
                        ...$observation->successful() ? [] : ['failure' => $tool->kind === 'knowledge' && $observation->stopReason === 'retrieval_profile_required'
                            ? ['code' => 'retrieval_profile_required', 'http_status' => null, 'retryable' => false]
                            : AgentToolFailure::summarize($observation->body, $tool->inputSchema)]];
                    $results[$id] = $body;
                    $type = $observation->successful() ? 'tool.completed' : 'tool.failed';
                    $details = $orders !== null ? ['tool_kind' => $tool->kind] : [
                        'tool' => $tool->name,
                        ...$observation->successful() ? AgentResearchProgress::resultDetails($tool, $observation->body) : [],
                        ...AgentResearchProgress::toolDetails($tool),
                    ];
                    $this->events->publish($run, $type, $orders === null ? $type : null,
                        $orders === null ? ['tool' => $tool->displayName] : [], [
                            'action_id' => $id, 'wave_id' => $waveId, 'execution_id' => $execution->id,
                            'physical_requests' => $observation->physicalRequests, ...$details,
                        ]);
                    if ($observation->stopReason === 'physical_hard_limit') $confirmation = 'physical_hard_limit';
                    if (in_array($observation->stopReason, ['mcp_confirmation_required', 'mcp_input_required', 'mcp_task_accepted'], true)) {
                        $interactions[] = ['reason' => $observation->stopReason, 'interaction' => $observation->stats['mcp'] ?? []];
                    }
                    $this->saveBarriers($run, $interactions, $confirmation);
                    $this->checkpoint($run, $evidence, $completed, $results, publishEvidence: $observation->successful());
                    app(AgentResearchResults::class)->publish($run, $execution, $evidence,
                        ['tool_display_name' => $tool->displayName, ...array_intersect_key($body, ['documents' => true])]);
                    $orders?->publishObservation($run, $execution->id, $completed);
                });
            };
            $observations = $this->diagnostics->measure($run, 'wave.execute', function () use ($tasks, $run, $waveTimeout, $sessionEvidence, $orders, $adopt): array {
                $observations = [];
                $batches = $sessionEvidence && $orders === null ? array_chunk($tasks, AgentWaveExecutor::concurrency(), true) : [$tasks];
                foreach ($batches as $batch) {
                    $this->control->ensureActive($run);
                    $observations += $this->executor->run($batch, diagnostics: $this->diagnostics->observer($run), timeoutSeconds: $waveTimeout,
                        onResult: $run->usesSessionEvidence() ? $adopt : null);
                }
                return $observations;
            }, ['operation' => 'parallel_wave', 'concurrency' => AgentWaveExecutor::concurrency()]);
            $this->control->ensureActive($run);
            $registered = $this->registeredTools($run);
            foreach ($ready as $id => $item) {
                if (isset($adopted[$id])) continue;
                $observation = $observations[$id] ?? new ResearchFailure('wave_result_missing');
                if (isset($registered[$item['execution']->id])) {
                    $observation = new AgentToolActionResult(['_api_tool_pending' => $registered[$item['execution']->id]], 0, false);
                }
                $adopt($id, $observation);
            }
            $this->checkpoint($run, $evidence, $completed, $results);
            $wave['status'] = $pending === [] ? 'completed' : 'waiting';
            $this->saveWave($run, $wave);
            // Save interaction/budget barriers even when composed API tools are still
            // outstanding; the next delivery must expose them before planning again.
            $this->saveBarriers($run, $interactions, $confirmation);
            if ($pending !== []) {
                // Attachment and barrier closure commit together. Ready callbacks are
                // dispatched after commit, so partial registration cannot strand a run.
                DB::transaction(function () use ($pending, $run, $waveId): void {
                    foreach ($pending as [$toolRunId, $item]) {
                        app(ToolContinuation::class)->attachAgent($toolRunId, $run, [
                            'wave_id' => $waveId, 'defer_dispatch' => false,
                            'action_id' => $item['action']->id, 'purpose' => $item['action']->purpose,
                            'execution_id' => $item['execution']->id, 'arguments' => $item['arguments'],
                            'tool' => ['name' => $item['tool']->name, 'display_name' => $item['tool']->displayName, 'kind' => $item['tool']->kind,
                                'executor_reference' => $item['tool']->executorReference, 'metadata' => $item['tool']->metadata],
                        ]);
                    }
                    app(ToolContinuation::class)->finishAgentWave($run);
                });
                return new AgentLoopOutcome('waiting_api_tool', $evidence, $completed, 'api_tool_pending');
            }
            // No async child remains. Close registration without enqueueing this
            // currently executing parent, then assess the complete wave synchronously.
            DB::transaction(function () use ($run, $wave): void {
                $locked = AgentRun::query()->forTenant($run->tenant_id)->lockForUpdate()->findOrFail($run->id);
                $this->control->ensureActive($locked);
                $locked->update(['result_json' => [...(array) $locked->result_json, 'wave_dispatching' => false]]);
                $this->events->publish($locked, 'wave.completed', data: $wave);
                $run->refresh();
            });
            if ($interactions !== []) return $this->awaitInteractions($run, $evidence, $completed);
            if ($confirmation !== null) return $this->awaitBudget($run, $evidence, $completed, $confirmation);
            if ($orders === null && $sessionEvidence && $fallbackSeconds === null && app(AgentRunDeadline::class)->activeRemaining($context) !== null
                && config('queue.connections.'.config('queue.default').'.driver') !== 'sync') {
                DB::transaction(function () use ($run): void {
                    $locked = AgentRun::query()->forTenant($run->tenant_id)->lockForUpdate()->findOrFail($run->id);
                    $this->control->ensureActive($locked);
                    $locked->forceFill(['status' => AgentRun::STATUS_QUEUED,
                        'result_json' => [...(array) $locked->result_json, 'research_continuation' => true]])->save();
                });

                return new AgentLoopOutcome('continue_research', $evidence, $completed);
            }
            // This is the only back-edge. No worker or dependent action can
            // advance until all wave observations have crossed the common barrier.
        }
    }

    /** Start with the validated search seeds. Live tool arguments still require an ordinary validated plan. */
    private function rejectedInitialPlanRecovery(AgentRun $run, array $tools, array $completed, ?AgentPlan $livePlan = null): ?AgentPlan
    {
        if ($completed !== [] || ! isset($tools['search_knowledge_base']) || $run->toolExecutions()->exists()) {
            return null;
        }
        $understanding = \App\Services\Chat\QuestionUnderstanding::fromArray($run->result_json['question_understanding'] ?? []);
        if (! $understanding->needsResearch() || $understanding->effectiveFollowUpTarget() !== 'sources') {
            return null;
        }
        $documentTasks = array_filter($understanding->subquestions, static fn ($task) => ($task['deliverable']['freshness'] ?? null) === 'source_context');
        if ($documentTasks === [] && $understanding->requiresCurrentObservation()) {
            return null;
        }
        if ($livePlan !== null && ($documentTasks === [] || ! $understanding->requiresCurrentObservation()
            || array_diff($livePlan->rejectionCodes, ['knowledge_query_required']) !== [])) {
            return null;
        }
        $queries = $documentTasks === [] ? $understanding->kbQueries : array_merge(...array_column($documentTasks, 'kb_queries'));
        $maximum = max(1, (int) config('agent.planner.max_actions_per_plan', 8));
        $actions = [];
        $alreadyPlanned = $livePlan?->actions ?? [];
        $usedIds = array_column([...$alreadyPlanned, ...($livePlan?->rejectedActions ?? [])], 'id');
        $availableSlots = max(0, min(data_get($run->input_json, 'web_text_turn') ? $maximum : 3, $maximum - count($alreadyPlanned)));
        $queries = array_values(array_unique(array_filter($queries)));
        foreach (array_slice($queries, 0, $availableSlots) as $query) {
            $id = 'recovery_search_'.count($actions);
            while (in_array($id, $usedIds, true)) {
                $id .= '_';
            }
            $actions[] = ['id' => $id, 'tool' => 'search_knowledge_base',
                'arguments' => ['query' => $query], 'purpose' => 'Retrieve documents for the validated request', 'depends_on' => []];
        }
        if ($actions === []) {
            return null;
        }
        $combined = app(AgentPlanParser::class)->parse(['decision' => 'tools', 'actions' => [
            ...array_map(static fn ($action) => $action->jsonSerialize(), $alreadyPlanned), ...$actions,
        ]], $tools, $maximum);

        return new AgentPlan($combined->decision, $combined->actions, $combined->estimate,
            $livePlan?->rejectedActions ?? [], $livePlan?->rejectionCodes ?? []);
    }

    /** A verifier can name a known file to open; only current authorized IDs can become actions. */
    private function documentGapPlan(AgentRun $run, array $tools, AgentEvidenceEnvelope $evidence, array $completed): ?AgentPlan
    {
        if (! isset($tools['read_knowledge_context'])) return null;
        $ids = [];
        foreach (data_get($run->result_json, 'session_context_gap.tasks', []) as $task) {
            if (($task['next_action'] ?? null) === 'read') {
                foreach ($task['source_document_ids'] ?? [] as $id) $ids[(int) $id] = true;
            }
        }
        if ($ids === []) return null;
        $known = array_column([...$evidence->documents(), ...$evidence->documentCoordinates()], 'document_id');
        $pending = array_intersect(array_keys($ids), $known);
        if ($pending === []) return null;
        // A current or retained page supplies a section map. The planner chooses a chapter from it.
        $observed = [];
        foreach ($evidence->apiTools() as $observation) {
            if (($observation['tool'] ?? null) === 'read_knowledge_context' && isset($observation['result']['section_map'])) {
                $observed[] = (int) $observation['result']['document_id'];
            }
        }
        // Even an inaccessible/depleted document is attempted only once before handing the gap back to planning.
        foreach ($run->toolExecutions()->where('tool_name', 'read_knowledge_context')->get(['arguments_json']) as $execution) {
            $observed[] = (int) ($execution->arguments_json['document_id'] ?? 0);
        }
        $maximum = max(1, (int) config('agent.planner.max_actions_per_plan', 20));
        $completeIds = array_column($completed, 'id');
        $actions = [];
        foreach (array_slice(array_diff($pending, $observed), 0, $maximum) as $id) {
            $actionId = 'open_source_'.$id;
            while (in_array($actionId, $completeIds, true)) $actionId .= '_r';
            $actions[] = ['id' => $actionId, 'tool' => 'read_knowledge_context', 'arguments' => ['document_id' => $id],
                'purpose' => 'Read the original document and its section map', 'depends_on' => []];
        }
        return $actions === [] ? null : app(AgentPlanParser::class)->parse(['decision' => 'tools', 'actions' => $actions],
            $tools, $maximum, $completeIds);
    }

    private function alreadyReadPage(AgentEvidenceEnvelope $evidence, array $arguments): bool
    {
        foreach ($evidence->apiTools() as $observation) {
            if (($observation['tool'] ?? null) !== 'read_knowledge_context' || ! isset($observation['result']['section_map'])) continue;
            $previous = $observation['arguments'] ?? [];
            if ((int) ($previous['document_id'] ?? 0) === (int) $arguments['document_id']
                && max(0, (int) ($previous['cursor'] ?? 0)) === $arguments['cursor']
                && max(1, min(3, (int) ($previous['limit'] ?? 1))) === $arguments['limit']
                && (! isset($arguments['source_version']) || ($observation['result']['source_version'] ?? null) === $arguments['source_version'])) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string,int> */
    private function executionDepths(AgentRun $run): array
    {
        $depths = [];
        foreach ($run->toolExecutions()->where('status', 'completed')->get(['result_meta_json']) as $execution) {
            $id = data_get($execution->result_meta_json, 'action_id');
            if (is_string($id)) {
                $depths[$id] = (int) data_get($execution->result_meta_json, 'dependency_depth', 1);
            }
        }

        return $depths;
    }

    private function researchTimeRemaining(AgentRun $run, AgentBudgetTracker $budget): float
    {
        return max(0, min($budget->remainingCollectionSeconds(), app(AgentRunDeadline::class)->remaining($run)
            - max(0, (float) config('agent.synthesis.time_reserve_seconds', 60))));
    }

    private function insufficientResearchTime(AgentRun $run, AgentBudgetTracker $budget, float $requiredSeconds, string $operation): bool
    {
        $remaining = $this->researchTimeRemaining($run, $budget);
        if ($remaining >= $requiredSeconds) return false;

        $span = $this->diagnostics->begin($run, 'research.skipped', [
            'operation' => $operation, 'reason' => 'deadline',
            'remaining_seconds' => $remaining, 'required_seconds' => $requiredSeconds,
        ]);
        $this->diagnostics->end($run, $span);

        return true;
    }

    /** Redelivery after an interrupted parent never blindly repeats in-flight calls. */
    private function recoverOpenWave(AgentRun $run, AgentEvidenceEnvelope $evidence, array &$completed, array $results, AgentBudgetTracker $budget): bool
    {
        $pending = [];
        $owned = [];
        foreach (array_keys((array) data_get($run->result_json, 'pending_api_tools', [])) as $id) {
            $tool = \App\ApiTools\Models\ApiToolRun::query()->forTenant($run->tenant_id)->find($id);
            if ($tool !== null) {
                $pending[$id] = [...(array) $tool->continuation, 'defer_dispatch' => false];
                $owned[] = data_get($tool->continuation, 'execution_id');
            }
        }
        DB::transaction(function () use ($run, $pending, $owned, $budget, $results, &$completed, $evidence): void {
            $locked = AgentRun::query()->forTenant($run->tenant_id)->lockForUpdate()->findOrFail($run->id);
            $this->control->ensureActive($locked);
            foreach ($locked->toolExecutions()->where('status', 'running')->get() as $execution) {
                if (in_array($execution->id, $owned, true)) continue;
                $meta = (array) $execution->result_meta_json;
                $quota = (int) ($meta['physical_quota'] ?? 0);
                $execution->forceFill(['status' => 'failed', 'error_code' => 'wave_interrupted',
                    'physical_request_count' => $quota, 'completed_at' => now()])->save();
                $completed[] = ['id' => $meta['action_id'] ?? 'interrupted_'.$execution->id, 'execution_id' => $execution->id,
                    'tool' => $execution->tool_name, 'kind' => $execution->tool_kind, 'status' => 'failed', 'error_code' => 'wave_interrupted',
                    'arguments_hash' => $meta['arguments_hash'] ?? null,
                    'failure' => ['code' => 'wave_interrupted', 'retryable' => false]];
                $budget->recordResult($quota, 0, false);
                $evidence->addWarning('wave_interrupted', $execution->tool_name);
            }
            $this->checkpoint($run, $evidence, $completed, $results);
            if ($pending === []) {
                $run->refresh();
                $run->forceFill(['status' => AgentRun::STATUS_RUNNING,
                    'result_json' => [...(array) $run->result_json, 'wave_dispatching' => false]])->save();
            }
        });
        if ($pending !== []) {
            DB::transaction(function () use ($pending, $run): void {
                foreach ($pending as $id => $handoff) app(ToolContinuation::class)->attachAgent($id, $run, $handoff);
                app(ToolContinuation::class)->finishAgentWave($run);
            });
            return true;
        }
        return false;
    }

    private function saveBarriers(AgentRun $run, array $interactions, ?string $confirmation): void
    {
        DB::transaction(function () use ($run, $interactions, $confirmation): void {
            $locked = AgentRun::query()->forTenant($run->tenant_id)->lockForUpdate()->findOrFail($run->id);
            $this->control->ensureActive($locked);
            $state = (array) $locked->result_json;
            if ($interactions !== []) $state['wave_mcp_interactions'] = $interactions;
            if ($confirmation !== null) $state['wave_budget_confirmation'] = $confirmation;
            $run->forceFill(['result_json' => $state])->save();
        });
    }

    private function awaitInteractions(AgentRun $run, AgentEvidenceEnvelope $evidence, array $completed): AgentLoopOutcome
    {
        $interactions = (array) data_get($run->result_json, 'wave_mcp_interactions', []);
        $first = $interactions[0];
        $this->control->awaitMcpInteraction($run, $first['reason'], [...$first['interaction'], 'interactions' => $interactions]);
        return new AgentLoopOutcome(match ($first['reason']) {
            'mcp_confirmation_required' => 'awaiting_mcp_confirmation', 'mcp_input_required' => 'awaiting_mcp_input', default => 'waiting_mcp_task',
        }, $evidence, $completed, $first['reason']);
    }

    private function awaitBudget(AgentRun $run, AgentEvidenceEnvelope $evidence, array $completed, string $reason): AgentLoopOutcome
    {
        $state = (array) $run->result_json;
        unset($state['wave_budget_confirmation']);
        $run->forceFill(['result_json' => $state])->save();
        $this->control->awaitConfirmation($run, $reason === 'logical_hard_limit'
            ? ['logical' => min(10, (int) config('agent.limits.confirmation_logical_extension_max', 25)), 'physical' => 1]
            : ['logical' => 0, 'physical' => min(25, (int) config('agent.limits.confirmation_physical_extension_max', 100))]);
        return new AgentLoopOutcome('awaiting_confirmation', $evidence, $completed, $reason);
    }

    private function checkpoint(AgentRun $run, AgentEvidenceEnvelope $evidence, array $completed, array $results, bool $publishEvidence = false): void
    {
        DB::transaction(function () use ($run, $evidence, $completed, $results, $publishEvidence): void {
            $locked = AgentRun::query()->forTenant($run->tenant_id)->lockForUpdate()->findOrFail($run->id);
            $this->control->ensureActive($locked);
            $state = [...(array) $locked->result_json, 'phase' => 'collection', 'retrieval_completed' => true,
                'evidence' => $evidence->jsonSerialize(), 'completed_actions' => $this->masker->maskArray($completed) ?? [],
                'action_results' => $this->masker->maskArray($results) ?? []];
            if ($publishEvidence && $run->usesConcurrentSession()) {
                $state['session_research']['published_evidence'] = $state['evidence'];
            }
            $run->forceFill(['result_json' => $state])->save();
        });
    }

    /** @return array<int,string> */
    private function registeredTools(AgentRun $run): array
    {
        $ids = array_keys((array) data_get($run->fresh()?->result_json, 'pending_api_tools', []));

        return ApiToolRun::query()->forTenant($run->tenant_id)->whereKey($ids)->get()->mapWithKeys(
            fn (ApiToolRun $tool): array => [(int) data_get($tool->continuation, 'execution_id') => $tool->id],
        )->all();
    }

    private function saveWave(AgentRun $run, array $wave): void
    {
        DB::transaction(function () use ($run, $wave): void {
            $locked = AgentRun::query()->forTenant($run->tenant_id)->lockForUpdate()->findOrFail($run->id);
            $this->control->ensureActive($locked);
            $waves = (array) data_get($locked->result_json, 'waves', []);
            $waves[$wave['id']] = $wave;
            $run->forceFill(['result_json' => [...(array) $locked->result_json, 'waves' => array_slice($waves, -20, null, true)]])->save();
        });
    }

    private function skipped(AgentRun $run, $action, $tool, string $code, array &$completed): void
    {
        $execution = $run->toolExecutions()->create(['logical_index' => (int) $run->toolExecutions()->max('logical_index') + 1,
            'tool_name' => $tool->name, 'tool_kind' => $tool->kind, 'status' => 'skipped', 'depends_on_json' => $action->dependsOn,
            'arguments_json' => $this->masker->maskArray($action->arguments) ?? [], 'error_code' => $code, 'physical_request_count' => 0, 'completed_at' => now()]);
        $completed[] = ['id' => $action->id, 'execution_id' => $execution->id, 'tool' => $tool->name, 'purpose' => $action->purpose,
            'status' => 'skipped', 'error_code' => $code];
    }

    private function history(array $completed, array $depths): array
    {
        return array_map(fn ($entry) => [
            ...array_intersect_key($entry, array_flip(['id', 'tool', 'status', 'purpose', 'failure', 'error_code'])),
            ...isset($depths[$entry['id']]) ? ['dependency_depth' => $depths[$entry['id']]] : [],
        ], array_slice($completed, -40));
    }

    private function signature(array $arguments): string
    {
        $normalize = function ($value) use (&$normalize) {
            if (! is_array($value)) return $value;
            if (! array_is_list($value)) ksort($value);
            return array_map($normalize, $value);
        };
        return hash('sha256', json_encode($normalize($arguments), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
