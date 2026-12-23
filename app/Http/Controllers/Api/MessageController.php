<?php

namespace App\Http\Controllers\Api;

use App\Agent\AgentEventPublisher;
use App\Ai\AiManager;
use App\Ai\AiResponse;
use App\FinOps\ChatTraceContext;
use App\FinOps\ChatTurnCostResolver;
use App\Jobs\UpdateConversationRecapJob;
use App\Mcp\Client\McpToolCallingService;
use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\ChatLog\ChatLogEntry;
use App\Services\ChatLog\ChatLogManager;
use App\Services\Kb\Chat\ChatRetrievalService;
use App\Services\Kb\Investigation\KbInvestigationService;
use App\Services\Kb\FewShotService;
use App\Services\Kb\Grounding\ConfidenceCalculator;
use App\Services\Kb\Provenance\ProvenanceToolFirewall;
use App\Services\Kb\Retrieval\RetrievalFilters;
use App\Support\Canonical\CanonicalType;
use App\Support\Kb\SourceType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use PactLaravel\Execution\StructuredAgentCall;

class MessageController extends Controller
{
    use \App\Http\Controllers\Api\Concerns\RespondsWithProvenance;

    /**
     * T3.4 — same sentinel as KbChatController. Centralizing on a class
     * constant per controller (not pulling into a shared trait yet) so
     * each controller's contract with the prompt is explicit on the
     * surface that's most likely to be touched together.
     */
    private const SELF_REFUSAL_SENTINEL = '__NO_GROUNDED_ANSWER__';

    private const AGENT_ACTIVITY_DATA_KEYS = [
        'tool', 'tool_kind', 'tool_display_name', 'mcp_server_name',
        'mcp_tool_name', 'mcp_debug', 'kb_debug', 'action_id', 'error_code',
        'tasks', 'research_flow_id', 'task_status',
        'findings', 'validation', 'purpose', 'result_count', 'result_kind', 'execution_id', 'research_run_id', 'order_lookup',
    ];

    public function index(
        Request $request,
        Conversation $conversation,
        AgentEventPublisher $agentEvents,
    ): JsonResponse {
        if ($conversation->user_id !== $request->user()->id) {
            abort(403);
        }

        $messages = $conversation->messages()
            ->orderBy('id')
            ->get(['id', 'agent_run_id', 'role', 'content', 'metadata', 'rating', 'created_at']);

        $runIds = $messages->pluck('agent_run_id')->filter()->unique()->values();
        $toolReferences = app(\App\Agent\AgentToolReferences::class)->forConversation($conversation, $runIds->all());
        // User messages carry the public run ID in metadata. Recover their
        // activity even if a failed or cancelled run never wrote an answer.
        $questionIdsByRun = $messages->where('role', 'user')
            ->mapWithKeys(fn (Message $message): array => is_string($id = $message->metadata['agent_run_id'] ?? null)
                ? [$id => $message->id] : []);
        $unanswered = $questionIdsByRun->isEmpty() ? collect() : AgentRun::query()
            ->forTenant($conversation->tenant_id)
            ->where('conversation_id', $conversation->id)
            ->whereIn('run_id', $questionIdsByRun->keys())
            ->whereNotIn('id', $runIds)
            ->get(['id', 'run_id', 'input_json'])
            ->filter(fn (AgentRun $run): bool => (int) data_get($run->input_json, 'user_message_id') === $questionIdsByRun[$run->run_id])
            ->mapWithKeys(fn (AgentRun $run): array => [$questionIdsByRun[$run->run_id] => $run->id]);
        $activityRunIds = $runIds->merge($unanswered->values());
        $activityByRun = $activityRunIds->isEmpty()
            ? collect()
            : AgentRunEvent::query()
                ->with('run:id,run_id,conversation_id')
                ->whereIn('agent_run_id', $activityRunIds)
                ->orderBy('agent_run_id')
                ->orderBy('sequence')
                ->get()
                ->groupBy('agent_run_id')
                ->map(function (Collection $events) use ($agentEvents): array {
                    $latestOrders = $events->last(fn (AgentRunEvent $event): bool => isset($event->payload_json['data']['order_executions']));

                    return $events->reject(fn (AgentRunEvent $event): bool => $event->type === \App\Agent\AgentProgressiveOrders::EVENT && $event !== $latestOrders)
                        ->map(fn (AgentRunEvent $event): array => $this->agentActivityEvent($event, $agentEvents))
                        ->values()->all();
                });

        $messages->each(function (Message $message) use ($activityByRun, $toolReferences, $unanswered): void {
            if ($message->role === 'user' && ($message->metadata['origin'] ?? null) === 'pact'
                && is_string($message->content) && class_exists(StructuredAgentCall::class)) {
                $message->setAttribute('content', app(StructuredAgentCall::class)->readable($message->content));
            }
            $activityRunId = $message->agent_run_id ?? $unanswered->get($message->id);
            $activity = $activityRunId === null ? [] : ($activityByRun->get($activityRunId) ?? []);
            if ($activity !== []) {
                $message->setAttribute('metadata', array_merge(
                    is_array($message->metadata) ? $message->metadata : [],
                    ['agent_activity' => $activity],
                ));
            }
            if ($message->role === 'assistant' && isset($toolReferences[$message->agent_run_id])) {
                $message->setAttribute('metadata', [...($message->metadata ?? []),
                    'tool_references' => $toolReferences[$message->agent_run_id]]);
            }
            $message->makeHidden('agent_run_id');
        });

        return response()->json($messages)->header('Cache-Control', 'private, no-store');
    }

    /** @return array<string,mixed> */
    private function agentActivityEvent(AgentRunEvent $event, AgentEventPublisher $publisher): array
    {
        $serialized = $publisher->serialize($event);
        $data = is_array($serialized['data'] ?? null) ? $serialized['data'] : [];
        $serialized['data'] = array_intersect_key($data, array_flip(self::AGENT_ACTIVITY_DATA_KEYS));

        return $serialized;
    }

    public function store(
        Request $request,
        Conversation $conversation,
        AiManager $ai,
        McpToolCallingService $toolCallingService,
        ChatRetrievalService $retrieval,
        KbInvestigationService $investigation,
        ChatLogManager $chatLog,
        FewShotService $fewShot,
        ConfidenceCalculator $confidence,
        ChatTurnCostResolver $costResolver,
    ): JsonResponse {
        if ($conversation->user_id !== $request->user()->id) {
            abort(403);
        }

        $validated = $request->validate(array_merge(
            [
                'content' => ['required', 'string', 'max:10000'],
                'depth' => ['nullable', 'integer', 'min:1', 'max:5'],
            ],
            // T2.7 — accept the same `filters.*` payload shape as
            // /api/kb/chat (validated by KbChatRequest). Inline here
            // rather than via FormRequest because MessageController
            // already validates `content` and switching to a custom
            // FormRequest would touch every route binding. The
            // resulting filter rule set is duplicated with
            // KbChatRequest::rules() — refactor to a shared trait
            // is a follow-up (M4 consolidamento).
            $this->retrievalFilterRules(),
        ));

        $question = $validated['content'];
        $projectKey = $conversation->project_key;
        $userId = $request->user()->id;
        $filters = $this->buildRetrievalFilters($request, $projectKey);
        $previousCitations = $conversation->messages()->where('role', 'assistant')->latest('id')->limit(10)->get()
            ->map(static fn ($message): mixed => data_get($message->metadata, 'citations'))
            ->first(static fn (mixed $citations): bool => is_array($citations) && $citations !== []) ?? [];

        // 1. Save user message
        $userMessage = $conversation->messages()->create([
            'role' => 'user',
            'content' => $question,
        ]);

        $startTime = microtime(true);

        // 2. Load conversation history
        $history = $conversation->messages()
            ->orderBy('id')
            ->get(['role', 'content'])
            ->map(fn (Message $m) => ['role' => $m->role, 'content' => $m->content])
            ->all();

        // Raw user text is deliberately NOT a vector query. The investigation
        // first interprets it using the mandatory admin profile, then performs
        // its bounded KB-only retrieve/read/filter loop. Its SearchResult has
        // only explicitly selected sources — no graph/rejected context can
        // reach the final prompt.
        $investigationResult = $investigation->investigate(
            question: $question,
            projectKey: $projectKey,
            filters: $filters,
            depth: (int) ($validated['depth'] ?? 3),
            conversationContext: is_array($conversation->session_recap) ? (string) ($conversation->session_recap['summary'] ?? '') : null,
            previousCitations: is_array($previousCitations) ? $previousCitations : [],
            actor: $request->user(),
            memoryOwner: $conversation,
            turnRecord: $userMessage,
        );
        $result = $investigationResult->search;
        $memoryEvidence = app(\App\Services\Chat\Reasoning\SessionFactMemory::class)->enabled()
            ? app(\App\Agent\Evidence\AgentEvidenceFactory::class)->fromSearchResult($result)->jsonSerialize() : [];
        if ($investigationResult->memoryAnswer !== null) {
            return $this->serverAnswerResponse($request, $conversation, $userMessage, $investigationResult->memoryAnswer,
                $chatLog, $startTime, false, 'verified-session-memory');
        }
        if ($investigationResult->intent?->understanding?->isAssistantConversation()) {
            return $this->assistantConversationResponse($request, $conversation, $userMessage,
                $investigationResult->intent->understanding, $chatLog, $startTime);
        }

        if ($investigationResult->stopReason === 'answer_provenance') {
            return $this->provenanceResponse($request, $conversation, $userMessage, $filters,
                $investigationResult->intent?->understanding?->language, $chatLog, $startTime);
        }
        if (config('reasoning.enabled')) {
            $history = array_values(array_filter($history, fn ($message) => $message['role'] === 'user'));
            $history[] = ['role' => 'user', 'content' => json_encode([
                'server_turn_context' => $investigationResult->intent?->understanding?->toArray(),
                'reasoning' => $investigationResult->intent?->understanding?->available && $conversation->project_key === $projectKey
                    ? app(\App\Services\Chat\Reasoning\ConversationReasoning::class)->context($conversation, $request->user(), $filters) : [],
                'policy' => 'Answer the active focus. Already communicated text is ONLY a repetition hint, not evidence. Do not repeat it unless explicitly requested or needed to explain an update. Use only current retrieved sources for facts. '.\App\Services\Chat\QuestionAction::ANSWER_INSTRUCTIONS,
            ])];
        }
        $chunks = $result->primary;
        $hasLiveTools = $investigationResult->isReady() && ($investigationResult->intent?->understanding?->needsResearch() ?? true)
            && $toolCallingService->canHandleToolCalling($request->user(), $projectKey);

        // A project without a profile fails closed with a configuration message;
        // insufficient or invalid investigation evidence never falls back to
        // the old generic semantic search or an MCP tool loop.
        if (! $investigationResult->isReady() || (
            $investigationResult->stopReason === 'recursive_retrieval_disabled'
            && $retrieval->shouldRefuse($result)
            && ! $hasLiveTools
        )) {
            return $this->refusalResponse(
                request: $request,
                chatLog: $chatLog,
                conversation: $conversation,
                question: $question,
                projectKey: $projectKey,
                userId: $userId,
                startTime: $startTime,
                reason: $investigationResult->refusalReason(),
                language: $investigationResult->intent?->understanding?->language,
                clarification: $investigationResult->intent?->understanding?->needsClarification ? $investigationResult->intent->understanding->clarification : null,
            );
        }

        // Historical answers are not retrieval evidence. In the recursive
        // path, omit them entirely so every factual input to the answer comes
        // from a source selected by the investigation.
        $fewShotExamples = $investigationResult->stopReason === 'recursive_retrieval_disabled'
            ? $fewShot->getExamples($userId, $projectKey)
            : [];

        // 5. Build system prompt with RAG context + few-shot examples.
        // v8.1 P0.2 — pass the typed blocks (expanded + rejected) so the
        // conversation prompt renders the ⚠ REJECTED / 📎 RELATED sections
        // identically to /api/kb/chat.
        $systemPrompt = view('prompts.kb_rag', array_merge(
            $retrieval->promptContext($result),
            [
                'projectKey' => $projectKey,
                'fewShotExamples' => $fewShotExamples,
                'layoutQuestion' => $question,
                'layoutTenant' => (string) $conversation->tenant_id,
                'retrievalInvestigation' => $investigationResult->answerPromptContext(),
                // The recap from the PREVIOUS turn — this turn's own update
                // (below, after the assistant message is saved) only takes
                // effect starting next turn, by design (async, off the
                // request path).
                'sessionRecap' => config('reasoning.enabled') ? null : $conversation->session_recap,
            ],
        ))->render();

        // 6. Send full history to AI provider
        // v8.16/W3 — one trace id per turn covering the whole MCP tool loop, so
        // every metered call in the loop + this turn's chat_logs row share it.
        $traceId = ChatTraceContext::newTraceId();
        $aiResponse = ChatTraceContext::within($traceId, fn (): AiResponse => $toolCallingService->chatWithTools(
            systemPrompt: $systemPrompt,
            messages: $history,
            options: [],
            user: $request->user(),
            context: [
                'conversation_id' => $conversation->id,
                'message_id' => $userMessage->id,
                'project_key' => $projectKey,
                // ADR 0028 phase 3 - the firewall verdict is computed HERE
                // because this is the only layer that has seen the retrieval
                // result. Externally-authored grounding is still quoted and
                // cited; it just does not get to reach the tool loop.
                'provenance_firewall' => app(ProvenanceToolFirewall::class)->assess($result)->toArray(),
            ],
        ));
        $toolCalls = $this->summarizeToolCallsForMetadata($aiResponse->toolCalls);

        $latencyMs = (int) ((microtime(true) - $startTime) * 1000);

        // 6b. T3.4 — sentinel detection. Mirrors KbChatController behaviour.
        // The LLM emits `__NO_GROUNDED_ANSWER__` when it can't ground the
        // answer in the provided context (prompt instruction in
        // prompts/kb_rag.blade.php "Refusal Protocol" section). Compare
        // with === after trim — substring matching would misfire on
        // partial answers that mention the sentinel as part of the body.
        if ($this->isSelfRefusalSentinel($aiResponse->content)) {
            return $this->convertSentinelToRefusal(
                request: $request,
                chatLog: $chatLog,
                conversation: $conversation,
                question: $question,
                projectKey: $projectKey,
                userId: $userId,
                chunks: $chunks,
                aiResponse: $aiResponse,
                latencyMs: $latencyMs,
                traceId: $traceId,
                language: $investigationResult->intent?->understanding?->language,
            );
        }

        // Real per-turn cost server-side, resolved only on the grounded path (after
        // the sentinel early-return, mirroring KbChatController — sentinel refusals
        // keep meta.cost null and let the chat-log driver persist the real cost).
        // Cache-warm from the metering hook that ran inside the trace context above.
        $cost = $costResolver->resolve(
            provider: $aiResponse->provider,
            model: $aiResponse->model,
            promptTokens: $aiResponse->promptTokens,
            completionTokens: $aiResponse->completionTokens,
            promptText: $question,
            completionText: $aiResponse->content,
            traceId: $traceId,
        );

        // 7. Build citations (shared origin-aware builder).
        $citations = $retrieval->buildCitations($result);

        // 7b. T3.5 — composite confidence score for the grounded answer.
        // Same formula as KbChatController; identical signal across both
        // chat surfaces lets the dashboard aggregate without de-duping
        // by route. The conversation flow has a thinner meta surface
        // (no search_strategy / retrieval_stats — search() doesn't
        // expose them) but the score itself is fully comparable.
        $confidenceScore = $confidence->compute(
            primaryChunks: $chunks,
            minThreshold: (float) config('kb.refusal.min_chunk_similarity', 0.45),
            answerWords: str_word_count($aiResponse->content),
            citationsCount: count($citations),
        );

        // 8. Save assistant message
        $memoryClaims = app(\App\Services\Chat\Reasoning\SessionMemoryConsolidator::class)->extract($memoryEvidence,
            $investigationResult->intent?->understanding, (string) $conversation->tenant_id, $projectKey);
        $assistantMessage = app(\App\Services\Chat\Reasoning\ConversationReasoning::class)->saveMessage($conversation, $userMessage, [
            'role' => 'assistant',
            'content' => $aiResponse->content,
            // T3.5 — populate the dedicated columns (T3.1) so SQL
            // aggregations don't have to scan messages.metadata JSON.
            'confidence' => $confidenceScore,
            'refusal_reason' => null,
            'metadata' => [
                'provider' => $aiResponse->provider,
                'model' => $aiResponse->model,
                'prompt_tokens' => $aiResponse->promptTokens,
                'completion_tokens' => $aiResponse->completionTokens,
                'total_tokens' => $aiResponse->totalTokens,
                // v8.16/W3 — server-resolved per-turn cost (R27 additive; null when
                // finops metering is off). FE reads these instead of computing.
                'cost' => $cost?->cost,
                'cost_currency' => $cost?->currency,
                'chunks_count' => $chunks->count(),
                'latency_ms' => $latencyMs,
                'citations' => $citations,
                'few_shot_count' => count($fewShotExamples),
                'tool_calls_count' => count($toolCalls),
                'tool_calls' => $toolCalls,
                'retrieval_investigation' => $result->meta['investigation'] ?? null,
                // T3.5 — confidence mirrored in metadata so the FE can
                // render the badge from a single read of the message
                // payload (no separate /confidence endpoint needed).
                'confidence' => $confidenceScore,
                'refusal_reason' => null,
            ],
        ], $memoryEvidence !== [] ? $memoryEvidence : ['documents' => $citations], $memoryClaims);

        // 8b. Async, incremental session-recap update — off the request
        // path so a slow/failed update never adds latency to (or breaks)
        // the turn just answered. Config-gated (kb.session_recap.enabled).
        if ((bool) config('kb.session_recap.enabled', true)) {
            UpdateConversationRecapJob::dispatch($conversation->id, (string) $conversation->tenant_id);
        }

        // 9. Log chat interaction (if enabled)
        $chatLog->log(new ChatLogEntry(
            sessionId: $request->header('X-Session-Id', (string) Str::uuid()),
            userId: $userId,
            question: $question,
            answer: $aiResponse->content,
            projectKey: $projectKey,
            aiProvider: $aiResponse->provider,
            aiModel: $aiResponse->model,
            chunksCount: $chunks->count(),
            sources: $chunks->pluck('document.source_path')->filter()->unique()->values()->all(),
            promptTokens: $aiResponse->promptTokens,
            completionTokens: $aiResponse->completionTokens,
            totalTokens: $aiResponse->totalTokens,
            latencyMs: $latencyMs,
            clientIp: $request->ip(),
            userAgent: $request->userAgent(),
            extra: [
                'few_shot_count' => count($fewShotExamples),
                'citations_count' => count($citations),
                'tool_calls_count' => count($toolCalls),
                'tool_calls' => $toolCalls,
                'retrieval_investigation' => $result->meta['investigation'] ?? null,
            ],
            traceId: $traceId,
        ));

        return response()->json([
            'id' => $assistantMessage->id,
            'role' => 'assistant',
            'content' => $aiResponse->content,
            'metadata' => $assistantMessage->metadata,
            'rating' => null,
            // T3.5 — top-level confidence + refusal_reason for FE shape
            // uniformity (same surface as /api/kb/chat happy path).
            'confidence' => $confidenceScore,
            'refusal_reason' => null,
            'created_at' => $assistantMessage->created_at,
        ]);
    }

    /**
     * T3.3 — refusal payload for the conversation flow.
     *
     * Persists an assistant message with role='assistant', the i18n
     * "no grounded answer" body, and metadata.refusal_reason +
     * metadata.confidence so the FE can render it as a RefusalNotice
     * (T3.7, deferred). Also writes the chat_log row so analytics see
     * the refusal turn. The DB-level columns `messages.refusal_reason`
     * + `messages.confidence` (T3.1) get populated alongside the
     * metadata blob — keeps SQL aggregation cheap without scanning JSON.
     */
    private function refusalResponse(
        Request $request,
        ChatLogManager $chatLog,
        Conversation $conversation,
        string $question,
        ?string $projectKey,
        int $userId,
        float $startTime,
        string $reason,
        ?string $language = null,
        ?string $clarification = null,
    ): JsonResponse {
        $latencyMs = (int) ((microtime(true) - $startTime) * 1000);
        $answer = $this->localizedRefusalMessage($reason, $language);
        if ($clarification !== null && $clarification !== '') {
            $answer = $clarification;
            $reason = 'focus_ambiguous';
        }

        $assistantMessage = $conversation->messages()->create([
            'role' => 'assistant',
            'content' => $answer,
            'confidence' => 0,
            'refusal_reason' => $reason,
            'metadata' => [
                'provider' => 'none',
                'model' => 'none',
                // v8.16/W3 — R27 shape uniformity (null: a pre-LLM refusal makes no
                // priced call).
                'cost' => null,
                'cost_currency' => null,
                'chunks_count' => 0,
                'latency_ms' => $latencyMs,
                'citations' => [],
                'refusal_reason' => $reason,
                'tool_calls_count' => 0,
                'tool_calls' => [],
                'confidence' => 0,
            ],
        ]);

        $conversation->touch();

        $chatLog->log(new ChatLogEntry(
            sessionId: $request->header('X-Session-Id', (string) Str::uuid()),
            userId: $userId,
            question: $question,
            answer: $answer,
            projectKey: $projectKey,
            aiProvider: 'none',
            aiModel: 'none',
            chunksCount: 0,
            sources: [],
            promptTokens: 0,
            completionTokens: 0,
            totalTokens: 0,
            latencyMs: $latencyMs,
            clientIp: $request->ip(),
            userAgent: $request->userAgent(),
            extra: [
                'refusal_reason' => $reason,
                'confidence' => 0,
                'tool_calls_count' => 0,
                'tool_calls' => [],
            ],
        ));

        // v8.8/W4 — record the content gap (side-channel; never breaks chat).
        app(\App\Services\Kb\Analytics\SearchFailureRecorder::class)
            ->record($projectKey, $question, $reason);

        return response()->json([
            'id' => $assistantMessage->id,
            'role' => 'assistant',
            'content' => $answer,
            'metadata' => $assistantMessage->metadata,
            'rating' => null,
            'confidence' => 0,
            'refusal_reason' => $reason,
            'created_at' => $assistantMessage->created_at,
        ]);
    }

    /**
     * T3.4 — exact-match sentinel detection (mirror of
     * KbChatController::isSelfRefusalSentinel). Whitespace tolerated;
     * substring matches are NOT treated as refusal.
     */
    private function isSelfRefusalSentinel(string $content): bool
    {
        return trim($content) === self::SELF_REFUSAL_SENTINEL;
    }

    /**
     * T3.8-BE — per-reason i18n with fallback (mirror of
     * KbChatController::localizedRefusalMessage). Uses
     * `kb.refusal.{reason}` first, degrades to `kb.no_grounded_answer`
     * if the per-reason key is missing. The translator returns the raw
     * key on a miss — we use that as the sentinel and never leak the
     * key to the user.
     */
    private function localizedRefusalMessage(string $reason, ?string $language = null): string
    {
        $perReasonKey = "kb.refusal.{$reason}";
        $perReasonMessage = __($perReasonKey, [], $language);

        if (is_string($perReasonMessage) && $perReasonMessage !== $perReasonKey) {
            return $perReasonMessage;
        }

        return (string) __('kb.no_grounded_answer', [], $language);
    }

    /**
     * T3.4 — sentinel-to-refusal conversion for the conversation flow.
     *
     * Differs from {@see refusalResponse()} (which handles `no_relevant_context`)
     * on two axes:
     *   1. `refusal_reason` is `'llm_self_refusal'` — retrieval succeeded
     *      but the LLM declared the chunks insufficient. The split lets
     *      the dashboard distinguish threshold-too-lenient from
     *      threshold-too-strict.
     *   2. The chat-log row + assistant message metadata carry the REAL
     *      provider/model/token counts (the LLM call was paid in full).
     *      Latency reflects retrieval+LLM, not retrieval-only.
     *
     * The assistant message body is replaced with the i18n placeholder
     * (NOT the literal sentinel) so the FE renders RefusalNotice instead
     * of leaking the protocol token to the user.
     */
    private function convertSentinelToRefusal(
        Request $request,
        ChatLogManager $chatLog,
        Conversation $conversation,
        string $question,
        ?string $projectKey,
        int $userId,
        Collection $chunks,
        AiResponse $aiResponse,
        int $latencyMs,
        ?string $traceId = null,
        ?string $language = null,
    ): JsonResponse {
        $reason = 'llm_self_refusal';
        $answer = $this->localizedRefusalMessage($reason, $language);

        $assistantMessage = $conversation->messages()->create([
            'role' => 'assistant',
            'content' => $answer,
            'confidence' => 0,
            'refusal_reason' => $reason,
            'metadata' => [
                'provider' => $aiResponse->provider,
                'model' => $aiResponse->model,
                'prompt_tokens' => $aiResponse->promptTokens,
                'completion_tokens' => $aiResponse->completionTokens,
                'total_tokens' => $aiResponse->totalTokens,
                // v8.16/W3 — R27 shape uniformity (null on refusal; the turn's real
                // cost is persisted on the chat_logs row by the driver).
                'cost' => null,
                'cost_currency' => null,
                'chunks_count' => $chunks->count(),
                'latency_ms' => $latencyMs,
                'citations' => [],
                'tool_calls_count' => 0,
                'tool_calls' => [],
                'refusal_reason' => $reason,
                'confidence' => 0,
            ],
        ]);

        $conversation->touch();

        $chatLog->log(new ChatLogEntry(
            sessionId: $request->header('X-Session-Id', (string) Str::uuid()),
            userId: $userId,
            question: $question,
            answer: $answer,
            projectKey: $projectKey,
            aiProvider: $aiResponse->provider,
            aiModel: $aiResponse->model,
            chunksCount: $chunks->count(),
            sources: $chunks->pluck('document.source_path')->filter()->unique()->values()->all(),
            promptTokens: $aiResponse->promptTokens,
            completionTokens: $aiResponse->completionTokens,
            totalTokens: $aiResponse->totalTokens,
            latencyMs: $latencyMs,
            clientIp: $request->ip(),
            userAgent: $request->userAgent(),
            extra: [
                'refusal_reason' => $reason,
                'tool_calls_count' => 0,
                'tool_calls' => [],
                'confidence' => 0,
            ],
            traceId: $traceId,
        ));

        // v8.8/W4 — record the content gap (LLM self-refusal). Side-channel.
        app(\App\Services\Kb\Analytics\SearchFailureRecorder::class)
            ->record($projectKey, $question, $reason);

        return response()->json([
            'id' => $assistantMessage->id,
            'role' => 'assistant',
            'content' => $answer,
            'metadata' => $assistantMessage->metadata,
            'rating' => null,
            'confidence' => 0,
            'refusal_reason' => $reason,
            'created_at' => $assistantMessage->created_at,
        ]);
    }

    /**
     * T2.7 — validation rules for the optional `filters.*` payload
     * mirroring `KbChatRequest::rules()`'s filter-only subset. Drives
     * `$request->validate()` in `store()`. Kept inline (not extracted
     * to a shared trait) so each controller's contract stays auditable
     * in one file; M4 consolidamento can refactor to a trait later.
     *
     * @return array<string, array<int, string>>
     */
    private function retrievalFilterRules(): array
    {
        $sourceTypeValues = collect(SourceType::cases())
            ->reject(fn (SourceType $t) => $t === SourceType::UNKNOWN)
            ->map(fn (SourceType $t) => $t->value)
            ->all();
        $sourceTypeRule = 'in:' . implode(',', $sourceTypeValues);

        $canonicalTypeValues = array_map(
            fn (CanonicalType $t) => $t->value,
            CanonicalType::cases(),
        );
        $canonicalTypeRule = 'in:' . implode(',', $canonicalTypeValues);

        return [
            'filters' => ['nullable', 'array'],
            'filters.project_keys' => ['nullable', 'array'],
            'filters.project_keys.*' => ['string', 'max:120'],
            'filters.tag_slugs' => ['nullable', 'array'],
            'filters.tag_slugs.*' => ['string', 'max:120'],
            'filters.source_types' => ['nullable', 'array'],
            'filters.source_types.*' => ['string', $sourceTypeRule],
            'filters.canonical_types' => ['nullable', 'array'],
            'filters.canonical_types.*' => ['string', $canonicalTypeRule],
            'filters.connector_types' => ['nullable', 'array'],
            'filters.connector_types.*' => ['string', 'max:120'],
            'filters.doc_ids' => ['nullable', 'array'],
            'filters.doc_ids.*' => ['integer', 'min:1'],
            'filters.collection_id' => ['nullable', 'integer', 'min:1'],
            'filters.folder_globs' => ['nullable', 'array'],
            'filters.folder_globs.*' => ['string', 'max:255'],
            'filters.date_from' => ['nullable', 'date'],
            'filters.date_to' => ['nullable', 'date', 'after_or_equal:filters.date_from'],
            'filters.languages' => ['nullable', 'array'],
            'filters.languages.*' => ['string', 'size:2'],
        ];
    }

    /**
     * T2.7 — constructs a {@see RetrievalFilters} DTO from the validated
     * request payload. When no `filters` block is present (legacy
     * composer), returns the legacy single-project DTO so retrieval
     * behaviour matches pre-T2.7 callers bit-for-bit.
     */
    private function buildRetrievalFilters(Request $request, ?string $conversationProject): RetrievalFilters
    {
        $f = $request->input('filters', []) ?? [];

        if ($f === []) {
            return RetrievalFilters::forLegacyProject($conversationProject);
        }

        $projectKeys = array_key_exists('project_keys', $f) && is_array($f['project_keys'])
            ? array_values(array_map('strval', $f['project_keys']))
            : ($conversationProject !== null && $conversationProject !== '' ? [(string) $conversationProject] : []);

        return new RetrievalFilters(
            projectKeys: $projectKeys,
            tagSlugs: array_values(array_map('strval', $f['tag_slugs'] ?? [])),
            sourceTypes: array_values(array_map('strval', $f['source_types'] ?? [])),
            canonicalTypes: array_values(array_map('strval', $f['canonical_types'] ?? [])),
            connectorTypes: array_values(array_map('strval', $f['connector_types'] ?? [])),
            docIds: array_values(array_map('intval', $f['doc_ids'] ?? [])),
            collectionId: isset($f['collection_id']) ? (int) $f['collection_id'] : null,
            folderGlobs: array_values(array_map('strval', $f['folder_globs'] ?? [])),
            dateFrom: $this->normaliseDate($f['date_from'] ?? null),
            dateTo: $this->normaliseDate($f['date_to'] ?? null),
            languages: array_values(array_map(
                fn ($v) => strtolower((string) $v),
                $f['languages'] ?? [],
            )),
        );
    }

    private function normaliseDate(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);
        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param  list<array<string, mixed>>  $toolCalls
     * @return list<array<string, mixed>>
     */
    private function summarizeToolCallsForMetadata(array $toolCalls): array
    {
        return array_map(
            static fn(array $toolCall): array => [
                'id' => (string) ($toolCall['id'] ?? ''),
                'name' => (string) ($toolCall['name'] ?? ''),
                'status' => (string) ($toolCall['status'] ?? 'completed'),
                'server_id' => $toolCall['server_id'] ?? null,
                'server_name' => $toolCall['server_name'] ?? null,
                'source' => $toolCall['source'] ?? null,
                'provenance' => is_array($toolCall['provenance'] ?? null) ? $toolCall['provenance'] : [],
                'pending_interaction_id' => $toolCall['pending_interaction_id'] ?? null,
                'prompt' => is_array($toolCall['prompt'] ?? null) ? $toolCall['prompt'] : null,
                'task_id' => $toolCall['task_id'] ?? null,
                'task' => is_array($toolCall['task'] ?? null) ? $toolCall['task'] : null,
                'error' => $toolCall['error'] ?? null,
            ],
            $toolCalls,
        );
    }
}
