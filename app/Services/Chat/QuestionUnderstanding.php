<?php

declare(strict_types=1);

namespace App\Services\Chat;

final readonly class QuestionUnderstanding
{
    public const FOLLOW_UP_TARGETS = ['sources', 'collected_only', 'previous_reply'];

    /** @param list<string> $kbQueries @param list<array{text:string,type:string}> $mentions */
    public function __construct(
        public ?string $language,
        public string $intent,
        public array $kbQueries,
        public array $mentions,
        public bool $referencesPreviousTurn,
        public bool $available = true,
        public array $focus = [],
        public array $subquestions = [],
        public array $resolvedReferences = [],
        public string $transition = 'new',
        public bool $needsClarification = false,
        public string $clarification = '',
        public ?string $failureReason = null,
        public ?QuestionAction $action = null,
        public ?QuestionContextMode $contextMode = null,
        public ?bool $requiresResearch = null,
        // Ephemeral proposal: deliberately excluded from conversation serialization.
        public ?array $initialPlan = null,
        public array $memoryDecisions = [],
        public array $memoryResolution = [],
        public array $failureDetails = [],
        public bool $requiresComposition = false,
        public string $followUpTarget = 'sources',
        public ?array $deliverable = null,
        public array $manualSelection = [],
    ) {}

    /** @return list<string> */
    public function mentionTexts(): array
    {
        return array_values(array_unique(array_column($this->mentions, 'text')));
    }

    public function asksForProvenance(): bool
    {
        // Do not shortcut a mixed request containing ordinary research tasks.
        return $this->available && ! $this->needsClarification && $this->referencesPreviousTurn
            && $this->effectiveAction() === QuestionAction::Provenance && count($this->subquestions) === 1
            && ($this->focus['aspect'] ?? '') === 'source_provenance'
            && ($this->subquestions[0]['aspect'] ?? '') === 'source_provenance';
    }

    public function targetIdentifiers(): array
    {
        return array_values(array_unique(array_merge($this->focus['identifiers'] ?? [], $this->resolvedReferences,
            ...array_map(fn ($sub) => $sub['identifiers'] ?? [], $this->subquestions))));
    }

    public function asksToReadSource(): bool
    {
        return $this->available && ! $this->needsClarification
            && $this->effectiveAction() === QuestionAction::ReadSource
            && count($this->subquestions) <= 1;
    }

    public function effectiveAction(): QuestionAction
    {
        if (! $this->available) {
            return QuestionAction::Research;
        }
        if ($this->needsClarification) {
            return QuestionAction::Clarify;
        }
        // Compatibility for persisted turns predating action. Only migrate typed
        // transitions; never infer a read/confirmation from historical prose.
        return $this->action ?? match ($this->transition) {
            'provenance' => QuestionAction::Provenance,
            'recap' => QuestionAction::Recap,
            default => QuestionAction::Research,
        };
    }

    public function isAssistantConversation(): bool
    {
        return $this->available && ! $this->needsClarification
            && in_array($this->effectiveAction(), [QuestionAction::Greeting, QuestionAction::Capabilities], true)
            && $this->subquestions === [] && $this->kbQueries === [];
    }

    public function effectiveContextMode(): QuestionContextMode
    {
        return $this->contextMode ?? ($this->referencesPreviousTurn ? QuestionContextMode::Conversation : QuestionContextMode::NewRequest);
    }

    public function needsResearch(): bool
    {
        if (! $this->available || $this->needsClarification || $this->isAssistantConversation()) {
            return false;
        }
        if ($this->deliverable !== null && $this->requiresCurrentObservation()) {
            return true;
        }
        return $this->requiresResearch ?? ! ($this->asksForProvenance() || $this->effectiveAction() === QuestionAction::Recap
            || ($this->asksToReadSource() && $this->referencesPreviousTurn));
    }

    public function requiresCurrentObservation(): bool
    {
        if (($this->deliverable['freshness'] ?? null) === 'current') {
            return true;
        }
        foreach (array_keys($this->subquestions ?: [$this->focus]) as $index) {
            if ($this->requiresCurrentObservationFor($index)) {
                return true;
            }
        }
        return false;
    }

    public function requiresCurrentObservationFor(int $index): bool
    {
        $task = $this->subquestions[$index] ?? [];
        return ($task['deliverable']['freshness'] ?? null) === 'current'
            || (count($this->subquestions) <= 1 && ($this->deliverable['freshness'] ?? null) === 'current')
            || array_filter($this->memoryDecisions, static fn ($decision) => ($decision['task_index'] ?? null) === $index
                && ($decision['refresh_requested'] ?? false) === true) !== []
            || array_filter($this->memoryResolution['tasks'] ?? [], static fn ($task) => ($task['task_index'] ?? null) === $index
                && ($task['decision'] ?? null) === 'refresh') !== [];
    }

    /** @return list<string> */
    public function currentTargetIdentifiers(): array
    {
        $identifiers = [];
        foreach (($this->subquestions ?: [$this->focus]) as $index => $task) {
            if ($this->requiresCurrentObservationFor($index)) {
                array_push($identifiers, ...($task['identifiers'] ?? []));
            }
        }

        return array_values(array_unique($identifiers));
    }

    public function effectiveFollowUpTarget(?array $coverageGap = null): string
    {
        if ($this->deliverable === null) {
            if ($this->followUpTarget === 'previous_reply' && (! $this->referencesPreviousTurn || $this->needsResearch()
                || in_array($coverageGap['next_action'] ?? null, ['read', 'search'], true))) {
                return 'sources';
            }
            return $this->followUpTarget;
        }
        if ($this->followUpTarget === 'collected_only') {
            return 'collected_only';
        }
        if (! $this->referencesPreviousTurn || $this->effectiveContextMode() === QuestionContextMode::Mixed || $this->requiresCurrentObservation()) {
            return 'sources';
        }
        // New factual detail can concern the same subject without transforming the earlier wording.
        $rewrite = $this->deliverable['kind'] === 'rewrite'
            && array_filter($this->subquestions, static fn ($sub) => ($sub['deliverable']['kind'] ?? 'rewrite') !== 'rewrite') === [];

        return $rewrite ? 'previous_reply' : 'sources';
    }

    /** Only these tasks may explain historical observations without refreshing them. */
    public function contextOnlyTasks(): array
    {
        if (! $this->available || $this->needsClarification) {
            return [];
        }
        if ($this->subquestions === []) {
            return ! $this->needsResearch() && $this->effectiveContextMode() === QuestionContextMode::Conversation
                ? [$this->focus] : [];
        }
        return array_filter($this->subquestions, fn ($sub, $index) => ! $this->forSubquestion($index)->needsResearch()
            && $this->forSubquestion($index)->effectiveContextMode() === QuestionContextMode::Conversation, ARRAY_FILTER_USE_BOTH);
    }

    public function toArray(): array
    {
        $target = $this->effectiveFollowUpTarget();

        return ['language' => $this->language, 'intent' => $this->intent, 'action' => $this->effectiveAction()->value, 'kb_queries' => $this->kbQueries,
            'mentions' => $this->mentions, 'references_previous_turn' => $this->referencesPreviousTurn,
            'available' => $this->available, 'focus' => $this->focus, 'subquestions' => $this->subquestions,
            'resolved_references' => $this->resolvedReferences, 'transition' => $this->transition,
            'needs_clarification' => $this->needsClarification, 'clarification' => $this->clarification,
            'failure_reason' => $this->failureReason, 'context_mode' => $this->effectiveContextMode()->value,
            'requires_research' => $this->needsResearch(),
            ...$this->deliverable === null ? [] : ['deliverable' => $this->deliverable],
            ...$this->memoryDecisions === [] ? [] : ['memory_decisions' => $this->memoryDecisions],
            ...$this->memoryResolution === [] ? [] : ['memory_resolution' => $this->memoryResolution],
            ...$this->failureDetails === [] ? [] : ['failure_details' => $this->failureDetails],
            ...$this->manualSelection === [] ? [] : ['project_manual_selection' => $this->manualSelection],
            ...$this->requiresComposition ? ['requires_composition' => true] : [],
            ...$target !== 'sources' ? ['follow_up_target' => $target] : []];
    }

    public function withMemoryRouting(array $subquestions, array $resolution): self
    {
        $research = array_filter($subquestions, fn ($sub) => $sub['requires_research'] ?? true) !== [];
        $modes = array_values(array_unique(array_column($subquestions, 'context_mode')));
        $mode = count($modes) > 1 ? QuestionContextMode::Mixed : (QuestionContextMode::tryFrom($modes[0] ?? '') ?? $this->effectiveContextMode());
        return new self($this->language, $this->intent, array_values(array_merge(...array_map(fn ($sub) => $sub['kb_queries'] ?? [], $subquestions))),
            $this->mentions, $mode !== QuestionContextMode::NewRequest, $this->available, $this->focus, $subquestions,
            $this->resolvedReferences, $this->transition, $this->needsClarification, $this->clarification, $this->failureReason,
            $this->action, $mode, $research, $resolution['fact_ids'] === [] ? $this->initialPlan : null, $this->memoryDecisions, $resolution, $this->failureDetails, $this->requiresComposition, $this->followUpTarget, $this->deliverable, $this->manualSelection);
    }

    /** Each branch owns an objective and search seeds, never the combined parent intent. */
    public function forSubquestion(int $index): self
    {
        $sub = $this->subquestions[$index];
        $focus = array_intersect_key($sub, array_flip(['topic', 'identifiers', 'aspect', 'fields']));
        $question = $sub['question'] ?? trim(implode(' ', [$sub['topic'], implode(' ', $sub['identifiers']), $sub['aspect']]));
        $queries = $sub['kb_queries'] ?? [$question];
        $deliverable = $sub['deliverable'] ?? (count($this->subquestions) === 1 ? $this->deliverable : null);
        if ($deliverable !== null && $this->requiresCurrentObservationFor($index)) {
            $deliverable['freshness'] = 'current';
        }
        return new self($this->language, $question, $queries,
            array_values(array_filter($this->mentions, fn ($mention) => in_array(is_array($mention) ? $mention['text'] : $mention, $sub['identifiers'], true))),
            (($sub['context_mode'] ?? null) === 'new' ? false : $this->referencesPreviousTurn), $this->available, $focus, [$sub],
            array_values(array_intersect($this->resolvedReferences, $sub['identifiers'])), $this->transition,
            $this->needsClarification, $this->clarification, $this->failureReason, $this->effectiveAction(),
            isset($sub['context_mode']) ? QuestionContextMode::from($sub['context_mode']) : $this->effectiveContextMode(),
            $sub['requires_research'] ?? $this->requiresResearch, null,
            array_map(fn ($decision) => [...$decision, 'task_index' => 0], array_values(array_filter($this->memoryDecisions,
                fn ($decision) => ($decision['task_index'] ?? null) === $index))), $this->memoryResolution === [] ? [] : [
                'tasks' => array_map(fn ($task) => [...$task, 'task_index' => 0], array_values(array_filter($this->memoryResolution['tasks'] ?? [], fn ($task) => $task['task_index'] === $index))),
                'fact_ids' => $this->memoryResolution['tasks'][$index]['fact_ids'] ?? [],
                'complete' => ($this->memoryResolution['tasks'][$index]['decision'] ?? '') === 'reuse',
            ], $this->failureDetails, $this->requiresComposition, $this->followUpTarget, $deliverable);
    }

    public static function fromArray(array $data): self
    {
        return new self($data['language'] ?? null, $data['intent'] ?? '', $data['kb_queries'] ?? [],
            $data['mentions'] ?? [], $data['references_previous_turn'] ?? false, $data['available'] ?? false,
            $data['focus'] ?? [], $data['subquestions'] ?? [], $data['resolved_references'] ?? [],
            $data['transition'] ?? 'new', $data['needs_clarification'] ?? false, $data['clarification'] ?? '', $data['failure_reason'] ?? null,
            isset($data['action']) ? (is_string($data['action']) ? QuestionAction::tryFrom($data['action']) ?? QuestionAction::Research : QuestionAction::Research) : null,
            is_string($data['context_mode'] ?? null) ? QuestionContextMode::tryFrom($data['context_mode']) : null,
            is_bool($data['requires_research'] ?? null) ? $data['requires_research'] : null, null,
            is_array($data['memory_decisions'] ?? null) ? $data['memory_decisions'] : [],
            is_array($data['memory_resolution'] ?? null) ? $data['memory_resolution'] : [],
            is_array($data['failure_details'] ?? null) ? $data['failure_details'] : [], ($data['requires_composition'] ?? false) === true,
            in_array($data['follow_up_target'] ?? null, self::FOLLOW_UP_TARGETS, true) ? $data['follow_up_target'] : 'sources',
            AnswerDeliverable::parse($data['deliverable'] ?? null),
            is_array($data['project_manual_selection'] ?? null) ? $data['project_manual_selection'] : []);
    }
}
