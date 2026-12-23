<?php

declare(strict_types=1);

namespace App\Services\Widget;

use App\Services\RuntimeSettings\GlobalSettingsResolver;
use App\Ai\AiManager;
use App\Ai\AiResponse;
use App\Models\WidgetKey;
use App\Models\WidgetSession;
use App\Models\WidgetSessionStep;
use App\Services\ChatLog\ChatLogEntry;
use App\Services\ChatLog\ChatLogManager;
use App\Services\Kb\Chat\ChatRetrievalService;
use App\Services\Kb\Investigation\KbSourceReader;
use App\Services\Chat\ChatQuestionPreprocessor;
use App\Services\Kb\Grounding\ConfidenceCalculator;
use App\Services\Kb\Retrieval\SearchResult;
use Illuminate\Support\Str;
use App\Support\SupportedLocale;

/**
 * WidgetOrchestratorService — il motore del loop ReAct del widget KITT
 * (port di KittOrchestratorService, fuso col RAG di AskMyDocs).
 *
 * A ogni turno:
 *   1. persiste gli step in entrata (messaggio utente, risultato del tool);
 *   2. esegue la retrieval RAG quando c'è una nuova domanda (scope = project
 *      della key; tenant già su TenantContext via ResolveWidgetKey, R30);
 *   3. compone il system prompt (regole agentiche KITT + grounding KB +
 *      snapshot della pagina) e la cronologia;
 *   4. chiama l'LLM in function-calling (tool_choice=auto): l'agente o
 *      RISPONDE groundato con citazioni, o emette UNA tool_call DOM;
 *   5. valida la tool_call contro lo snapshot (sorgente di verità); se non
 *      valida, ripropone con diagnostica fino a max_consecutive_errors → blocked;
 *   6. persiste lo step in uscita e ritorna il payload al FE.
 *
 * ADR fusione: tool_choice=auto (non `required` come KITT puro) per preservare
 * le risposte RAG con citazioni accanto alle azioni sul DOM.
 */
final class WidgetOrchestratorService
{
    /** Tentativi massimi di rigenerare una tool_call valida nello stesso turno. */
    private const MAX_TOOL_RETRIES = 4;

    /** Cronologia massima passata al modello (turni recenti). */
    private const HISTORY_LIMIT = 24;

    public function __construct(
        private readonly WidgetSkillRegistry $skills,
        private readonly WidgetToolCatalog $catalog,
        private readonly WidgetToolValidator $toolValidator,
        private readonly ChatRetrievalService $retrieval,
        private readonly ConfidenceCalculator $confidence,
        private readonly AiManager $ai,
        private readonly WidgetPiiMasker $piiMasker,
        private readonly ChatLogManager $chatLog,
        private readonly ChatQuestionPreprocessor $preprocessor,
        private readonly KbSourceReader $sourceReader,
    ) {}

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    public function start(WidgetKey $key, array $snapshot, ?string $userMessage, ?string $pageUrl, ?string $origin, ?\App\Models\WidgetIdentity $identity = null, ?string $locale = null): array
    {
        $session = $this->openSession($key, $pageUrl, $origin, $identity, $locale);

        return $this->runTurn($session, $snapshot, $userMessage, null);
    }

    /**
     * Open a widget session without invoking the legacy synchronous DOM loop.
     * The durable data-agent endpoint uses this factory so both paths pin the
     * exact same key, project, identity and locale boundaries.
     */
    public function openSession(
        WidgetKey $key,
        ?string $pageUrl,
        ?string $origin,
        ?\App\Models\WidgetIdentity $identity = null,
        ?string $locale = null,
    ): WidgetSession {
        return WidgetSession::create([
            // tenant_id auto-fill via BelongsToTenant (= tenant della key, R30).
            'widget_key_id' => $key->id,
            'widget_identity_id' => $identity?->id,
            'project_key' => $key->project_key,
            'public_session_id' => (string) Str::uuid(),
            'status' => WidgetSession::STATUS_ACTIVE,
            'skill' => $key->skill,
            'page_url' => $pageUrl,
            'origin' => $origin,
            'locale' => SupportedLocale::normalize($locale),
            'meta' => ['consecutive_errors' => 0],
        ]);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>|null  $toolResult
     * @return array<string, mixed>
     */
    public function step(WidgetSession $session, array $snapshot, ?string $userMessage, ?array $toolResult): array
    {
        return $this->runTurn($session, $snapshot, $userMessage, $toolResult);
    }

    /**
     * Ritorna il manifest della skill associato alla sessione.
     * Usato dal controller /exec-tool per verificare i tool abilitati.
     *
     * @return array<string, mixed>
     */
    public function getSkillManifest(WidgetSession $session): array
    {
        return $this->skills->get((string) $session->skill) ?? [];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>|null  $toolResult
     * @return array<string, mixed>
     */
    private function runTurn(WidgetSession $session, array $snapshot, ?string $userMessage, ?array $toolResult): array
    {
        $turn = null;
        if (is_string($userMessage) && $userMessage !== '') {
            $turn = $this->addStep($session, WidgetSessionStep::KIND_USER_MESSAGE, args: ['content' => $userMessage]);
        }
        $turn ??= $session->steps()->where('kind', WidgetSessionStep::KIND_USER_MESSAGE)->latest('id')->first();
        if (is_array($toolResult)) {
            $this->addStep(
                $session,
                WidgetSessionStep::KIND_TOOL_RESULT,
                tool: (string) ($toolResult['tool'] ?? ''),
                args: $toolResult,
                diagnostic: is_array($toolResult['diagnostic'] ?? null) ? $toolResult['diagnostic'] : null,
            );
        }

        $manifest = $this->skills->get((string) $session->skill) ?? [];
        $enabled = array_values(array_filter((array) ($manifest['tools_enabled'] ?? []), 'is_string'));

        // F1.4 — host tools (HTP): definizioni fornite inline dalla pagina ospite
        // dentro snapshot.host_tools. Doppio gate: ammessi all'LLM SOLO se la
        // skill ha host_tools_enabled === true (capability) E la widget key della
        // sessione ha host_tools_enabled === true (interruttore operativo del
        // cliente, gestito da UI admin); altrimenti il ramo è ignorato del tutto.
        // Filtrati per host_tools_allowlist (prefisso/nome) quando presente.
        $hostTools = $this->resolveHostTools($manifest, $snapshot, $session);
        $hostToolNames = array_map(static fn (array $t): string => (string) $t['name'], $hostTools);

        $tools = array_merge(
            $this->catalog->openAiTools($enabled),
            $this->wrapHostTools($hostTools),
        );

        // #4 — Stesso grounding gate delle altre chat channel (v8.1): i chunk
        // sotto-floor NON diventano contesto KB autorevole con citazioni sulla
        // widget PUBBLICA (era il refusal-bypass sulla superficie più esposta).
        // shouldRefuse() ⇒ trattiamo la KB come assente: niente context groundato,
        // niente citazioni; l'agente o esegue un'azione DOM o dichiara di non
        // avere l'informazione in KB.
        $result = null;
        $understanding = null;
        $memoryEvidence = [];
        if (is_string($userMessage) && $userMessage !== '') {
            $memory = app(\App\Services\Chat\Reasoning\ConversationReasoning::class);
            $understanding = $memory->enabled() && $turn !== null
                ? $memory->prepare($session, $turn, $userMessage)
                : $this->preprocessor->interpret($userMessage);
            if ($turn !== null && $understanding->asksForProvenance()) {
                $attribution = app(\App\Services\Chat\AnswerProvenance::class)->explain($session, $turn, null, $understanding->language ?? $session->locale);
                return $this->finishWithAnswer($session, $snapshot, new AiResponse(
                    content: $attribution->answer, provider: 'server', model: 'answer-provenance',
                ), null, $attribution->citations, microtime(true), $userMessage, $turn,
                    ['grounding' => $attribution->grounding, 'tool_sources' => $attribution->toolSources]);
            }
            if ($memory->enabled() && $understanding->needsClarification) {
                return $this->finishWithAnswer($session, $snapshot, new AiResponse(
                    content: $understanding->clarification ?: (str_starts_with((string) $session->locale, 'it')
                        ? 'A quale elemento ti riferisci?' : 'Which item do you mean?'),
                    provider: 'server', model: 'focus-clarification',
                ), null, [], microtime(true), $userMessage, $turn);
            }
            $remembered = app(\App\Services\Chat\Reasoning\SessionFactMemory::class)->answer($session, $understanding);
            if ($remembered !== null) {
                return $this->finishWithAnswer($session, $snapshot, new AiResponse(content: $remembered->answer,
                    provider: 'server', model: 'verified-session-memory'), null, $remembered->citations, microtime(true), $userMessage, $turn,
                    ['grounding' => $remembered->grounding, 'tool_sources' => $remembered->toolSources]);
            }
            $query = $understanding->kbQueries[0] ?? $userMessage;
            $retrieved = $this->retrieval->retrieve($query, (string) $session->project_key, null);
            if ($understanding->available && $understanding->referencesPreviousTurn) {
                $retrieved = $this->withPreviouslyCitedSources($session, $retrieved, $understanding);
            }
            $result = $this->retrieval->shouldRefuse($retrieved) ? null : $retrieved;
        }
        if ($result !== null && app(\App\Services\Chat\Reasoning\SessionFactMemory::class)->enabled()) {
            $memoryEvidence = app(\App\Agent\Evidence\AgentEvidenceFactory::class)->fromSearchResult($result)->jsonSerialize();
        }
        $citations = $result !== null
            ? $this->retrieval->buildCitations($result)
            : (is_array($toolResult) ? $this->citationsForLatestToolContinuation($session) : []);

        // #7/#15 — i tool si inviano SOLO se il provider attivo espone il
        // function-calling OpenAI-shape (openai/openrouter/fake). Mandare i tool
        // a un provider che li droppa (anthropic/gemini/regolo) farebbe degradare
        // il widget a chat-only in SILENZIO (toolCalls sempre []); meglio non
        // inviarli affatto e degradare in modo pulito. E quando la lista è vuota,
        // la chiave `tools` va OMESSA del tutto: `"tools": []` è un 400 su OpenAI.
        $toolsForTurn = $this->providerSupportsToolCalling() ? $tools : [];

        // R40 nit#2 — quando non ci sono tool disponibili (provider non
        // tool-capable o nessun tool abilitato), il prompt NON deve istruire
        // l'LLM a emettere tool_call: degrado pulito a solo-risposta (R43 OFF-path),
        // niente istruzioni agentiche fuorvianti.
        $systemPrompt = $this->buildSystemPrompt($snapshot, $result, $hostTools, $toolsForTurn !== []);
        if ($understanding?->language !== null) {
            $systemPrompt .= "\nAnswer in {$understanding->language}; preserve identifiers and citations exactly.";
        }
        if (config('reasoning.enabled')) {
            $savedUnderstanding = data_get($turn?->args_json, 'reasoning.understanding');
            $systemPrompt .= "\nCurrent turn (server interpretation, not evidence): ".json_encode($understanding?->toArray() ?? $savedUnderstanding);
            if (($understanding?->available ?? ($savedUnderstanding['available'] ?? false))) {
                $systemPrompt .= "\nMemory navigation and repetition hints, NOT evidence: ".json_encode(app(\App\Services\Chat\Reasoning\ConversationReasoning::class)->context($session));
            }
            $systemPrompt .= "\nAnswer only the active focus. If needs_clarification is true, ask the supplied clarification without inventing facts or calling tools. Earlier assistant prose is not evidence.";
            $systemPrompt .= "\n".\App\Services\Chat\QuestionAction::ANSWER_INSTRUCTIONS;
        }
        $request = $turn?->args_json['content'] ?? null;
        if (is_string($request) && $request !== '') {
            $systemPrompt .= \App\Agent\AnswerTemplate::hint($request, (string) $session->tenant_id, $session->project_key);
        }
        $baseMessages = $this->buildMessages($session);
        $navigateAllowlist = $this->navigateAllowlist($session);

        $start = microtime(true);
        $errors = (int) data_get($session->meta, 'consecutive_errors', 0);
        $extra = [];

        for ($attempt = 0; $attempt < self::MAX_TOOL_RETRIES; $attempt++) {
            $options = ['temperature' => 0];
            if ($toolsForTurn !== []) {
                $options['tools'] = $toolsForTurn;
                $options['tool_choice'] = 'auto';
            }
            $response = $this->ai->chatWithHistory($systemPrompt, array_merge($baseMessages, $extra), $options);

            if ($response->toolCalls === []) {
                return $this->finishWithAnswer($session, $snapshot, $response, $result, $citations, $start, $userMessage, $turn, memoryEvidence: $memoryEvidence);
            }

            $call = $response->toolCalls[0];
            $name = (string) ($call['name'] ?? '');
            $args = $this->decodeArgs((string) ($call['arguments'] ?? '{}'));

            // F1.4 — host tool: NON validato contro lo snapshot (lo schema vive
            // sulla pagina ospite, non nel catalogo/snapshot DOM) e NON eseguito
            // server-side: si ritorna al FE marcato execution:"host" perché lo
            // esegua FE-proxied verso l'app ospite (spec §3.3).
            if (in_array($name, $hostToolNames, true)) {
                return $this->finishWithToolCall(
                    $session,
                    $snapshot,
                    $name,
                    $args,
                    $response,
                    $start,
                    citations: $citations,
                    isHost: true,
                );
            }

            $verdict = $this->toolValidator->validate($name, $args, $snapshot, $enabled, $navigateAllowlist);
            if ($verdict['ok']) {
                return $this->finishWithToolCall($session, $snapshot, $name, $args, $response, $start, $citations);
            }

            $errors++;
            $extra[] = ['role' => 'assistant', 'content' => '[azione] '.$name.' '.$this->json($args)];
            $extra[] = ['role' => 'user', 'content' => '[risultato] '.$name.' ok=false error='.(string) $verdict['error']];

            if ($errors >= $this->maxConsecutiveErrors($manifest)) {
                return $this->finishBlocked($session, (string) ($verdict['error'] ?? 'Too many invalid actions.'), $errors);
            }
        }

        return $this->finishBlocked($session, 'The assistant could not produce a valid action.', $errors);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function finishWithAnswer(
        WidgetSession $session,
        array $snapshot,
        AiResponse $response,
        ?SearchResult $result,
        array $citations,
        float $start,
        ?string $userMessage = null,
        ?WidgetSessionStep $turn = null,
        array $attributionMetadata = [],
        array $memoryEvidence = [],
    ): array
    {
        $latency = (int) ((microtime(true) - $start) * 1000);
        $confidence = $result !== null
            ? $this->confidence->compute(
                primaryChunks: $result->primary,
                minThreshold: (float) config('kb.refusal.min_chunk_similarity', 0.45),
                answerWords: str_word_count($response->content),
                citationsCount: count($citations),
            )
            : 0;

        $understanding = $turn === null ? null : \App\Services\Chat\QuestionUnderstanding::fromArray((array) data_get($turn->args_json, 'reasoning.understanding', []));
        $memoryClaims = $attributionMetadata === [] ? app(\App\Services\Chat\Reasoning\SessionMemoryConsolidator::class)->extract(
            $memoryEvidence, $understanding, (string) $session->tenant_id, $session->project_key) : [];
        if ($memoryClaims !== []) $attributionMetadata['grounding']['memory_claims'] = $memoryClaims;
        \Illuminate\Support\Facades\DB::transaction(function () use ($session, $snapshot, $response, $citations, $latency, $attributionMetadata, $memoryEvidence, $turn): void {
            $answer = $this->addStep(
                $session,
                WidgetSessionStep::KIND_BOT_MESSAGE,
                args: [
                    'content' => $response->content,
                    'citations' => $this->compactCitations($citations),
                    ...$attributionMetadata,
                ],
                snapshotIn: $snapshot,
                tokensIn: $response->promptTokens,
                tokensOut: $response->completionTokens,
                latency: $latency,
            );
            if ($turn !== null && config('reasoning.enabled')) {
                // Only the final saved answer finishes a turn. A tool-call preamble is not a completed fact.
                app(\App\Services\Chat\Reasoning\ConversationReasoning::class)->finish(
                    $session, $turn, $answer, $memoryEvidence !== [] ? $memoryEvidence : ($attributionMetadata !== [] ? [] : ['documents' => $citations]),
                );
            }
            $this->resetErrors($session, WidgetSession::STATUS_ACTIVE);
        });

        // #30 — logga il turno Q&A su chat_logs come ogni altra channel (web,
        // API, MCP): senza, tab admin Chat Logs / AdminMetrics / AiInsights /
        // chat-log:prune sono ciechi al traffico widget. ChatLogManager::log è
        // never-throw (try/catch interno), quindi non rompe mai il percorso utente.
        $this->logChat($session, $userMessage, $response, $result, $latency);

        return [
            'session' => $this->sessionPayload($session),
            'type' => 'message',
            'answer' => $response->content,
            'citations' => $citations,
            'confidence' => $confidence,
            'meta' => $this->turnMeta($response, $latency),
        ];
    }

    /**
     * Persist only the citation fields needed to replay source chips and open
     * the source viewer. Hashes are retained for memory revalidation; scores remain response-only;
     * snippets/headings are retained and pass through addStep's PII masker.
     *
     * @param  list<array<string, mixed>>  $citations
     * @return list<array<string, mixed>>
     */
    private function compactCitations(array $citations): array
    {
        return collect($citations)
            ->filter(fn (mixed $citation): bool => is_array($citation))
            ->map(static function (array $citation): array {
                $chunks = collect((array) ($citation['chunks'] ?? []))
                    ->filter(fn (mixed $chunk): bool => is_array($chunk))
                    ->map(static fn (array $chunk): array => [
                        'chunk_id' => $chunk['chunk_id'] ?? null,
                        'evidence_hash' => $chunk['evidence_hash'] ?? null,
                        'heading' => is_string($chunk['heading'] ?? null) ? $chunk['heading'] : null,
                        'snippet' => is_string($chunk['snippet'] ?? null) ? $chunk['snippet'] : '',
                    ])
                    ->values()
                    ->all();

                return [
                    'document_id' => $citation['document_id'] ?? null,
                    'title' => is_string($citation['title'] ?? null) ? $citation['title'] : 'Untitled',
                    'source_path' => is_string($citation['source_path'] ?? null) ? $citation['source_path'] : null,
                    'source_type' => is_string($citation['source_type'] ?? null) ? $citation['source_type'] : null,
                    'slug' => is_string($citation['slug'] ?? null) ? $citation['slug'] : null,
                    'project_key' => is_string($citation['project_key'] ?? null) ? $citation['project_key'] : null,
                    'generation_source' => is_string($citation['generation_source'] ?? null)
                        ? $citation['generation_source']
                        : null,
                    'headings' => collect((array) ($citation['headings'] ?? []))
                        ->filter(fn (mixed $heading): bool => is_string($heading) && $heading !== '')
                        ->unique()
                        ->values()
                        ->all(),
                    'chunks_used' => is_int($citation['chunks_used'] ?? null)
                        ? $citation['chunks_used']
                        : count($chunks),
                    'origin' => is_string($citation['origin'] ?? null) ? $citation['origin'] : null,
                    'chunks' => $chunks,
                ];
            })
            ->values()
            ->all();
    }

    private function withPreviouslyCitedSources(WidgetSession $session, SearchResult $result, \App\Services\Chat\QuestionUnderstanding $understanding): SearchResult
    {
        $mentions = $understanding->targetIdentifiers() ?: $understanding->mentionTexts();
        if ($mentions === [] && config('reasoning.enabled') && $understanding->transition !== 'recap') {
            return $result;
        }
        $previous = $session->steps()->where('kind', WidgetSessionStep::KIND_BOT_MESSAGE)->orderByDesc('step_index')->first(['args_json']);
        $citations = array_merge(data_get($previous?->args_json, 'citations', []),
            config('reasoning.enabled') ? app(\App\Services\Chat\Reasoning\ConversationReasoning::class)->citations($session) : []);
        if (! is_array($citations)) {
            return $result;
        }
        $anchors = collect();
        foreach (array_slice($citations, 0, 12) as $citation) {
            if (! is_array($citation) || ! is_numeric($citation['document_id'] ?? null)) {
                continue;
            }
            $chunkId = (int) data_get($citation, 'chunks.0.chunk_id', 0);
            if ($chunkId < 1) {
                continue;
            }
            $source = $this->sourceReader->readCandidate([
                'document' => ['id' => (int) $citation['document_id']], 'chunk_id' => $chunkId,
            ], (string) $session->project_key);
            if ($source === null || ($mentions !== [] && ! array_filter($mentions, static fn (string $term): bool => \App\Services\Chat\Reasoning\EvidenceProjector::contains($source['excerpt'], $term)))) {
                continue;
            }
            $anchors->push([
                'chunk_id' => $chunkId, 'chunk_text' => $source['excerpt'],
                'chunk_hash' => hash('sha256', $source['excerpt']),
                'vector_score' => 1.0, 'rerank_score' => 1.0,
                'project_key' => $session->project_key,
                'document' => [
                    'id' => $source['document_id'], 'title' => $source['title'],
                    'source_path' => $source['source_path'], 'source_type' => $source['source_type'],
                ],
            ]);
        }

        return $anchors->isEmpty() ? $result : new SearchResult($anchors, collect(), collect(), $result->meta, collect());
    }

    /**
     * Carry the latest masked citation set across an automatic tool-result
     * continuation. A fresh user message never inherits previous sources.
     *
     * @return list<array<string, mixed>>
     */
    private function citationsForLatestToolContinuation(WidgetSession $session): array
    {
        $toolCall = $session->steps()
            ->where('kind', WidgetSessionStep::KIND_TOOL_CALL)
            ->orderByDesc('step_index')
            ->first(['step_index']);
        if ($toolCall === null) {
            return [];
        }

        // Only an uninterrupted tool-result tail belongs to that call. This
        // prevents a later, ungrounded turn from inheriting an older answer's
        // sources merely because they are the latest non-empty citations.
        $tailKinds = $session->steps()
            ->where('step_index', '>', $toolCall->step_index)
            ->pluck('kind');
        if ($tailKinds->contains(fn (string $kind): bool => $kind !== WidgetSessionStep::KIND_TOOL_RESULT)) {
            return [];
        }

        $citationStep = $session->steps()
            ->where('kind', WidgetSessionStep::KIND_BOT_MESSAGE)
            ->where('step_index', $toolCall->step_index - 1)
            ->first(['args_json']);
        $citations = data_get($citationStep?->args_json, 'citations');

        $citations = is_array($citations) ? array_values(array_filter($citations, 'is_array')) : [];
        if (! config('reasoning.enabled')) {
            return $citations;
        }
        return array_values(array_filter($citations, fn ($citation) => $this->sourceReader->readCandidate([
            'document' => ['id' => $citation['document_id'] ?? 0],
            'chunk_id' => data_get($citation, 'chunks.0.chunk_id', 0),
        ], (string) $session->project_key) !== null));
    }

    /**
     * #30 — Persiste il turno Q&A del widget su chat_logs (canale 'widget').
     * Solo quando c'è una vera domanda utente (non sui turni di reiniezione
     * tool, dove $userMessage è null).
     */
    private function logChat(WidgetSession $session, ?string $userMessage, AiResponse $response, ?SearchResult $result, int $latency): void
    {
        if (! is_string($userMessage) || $userMessage === '') {
            return;
        }

        $request = request();

        $this->chatLog->log(new ChatLogEntry(
            sessionId: (string) $session->public_session_id,
            userId: null,
            question: $userMessage,
            answer: $response->content,
            projectKey: (string) $session->project_key,
            aiProvider: $response->provider,
            aiModel: $response->model,
            chunksCount: $result?->primary->count() ?? 0,
            sources: $result !== null ? $this->retrieval->collectSources($result) : [],
            promptTokens: $response->promptTokens,
            completionTokens: $response->completionTokens,
            totalTokens: $response->totalTokens,
            latencyMs: $latency,
            clientIp: $request?->ip(),
            userAgent: $request?->userAgent(),
            extra: ['channel' => 'widget'],
            // NON 'anonymous': quel flag attiva la data-minimisation della chat
            // anonima (v8.8.3) che azzera question/answer. Il widget è
            // key-autenticato e l'admin deve vedere il contenuto come per le
            // altre channel; l'assenza di account è già riflessa da userId=null.
            anonymous: false,
        ));
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function finishWithToolCall(
        WidgetSession $session,
        array $snapshot,
        string $name,
        array $args,
        AiResponse $response,
        float $start,
        array $citations = [],
        bool $isHost = false,
    ): array
    {
        $latency = (int) ((microtime(true) - $start) * 1000);
        $def = $isHost ? [] : ($this->catalog->definition($name) ?? []);

        // A tool call may be grounded by the same retrieval as a normal
        // answer. Persist a replayable, PII-masked citation-bearing bot step
        // before the action so the viewer remains available throughout the
        // automatic tool loop (including terminal report_* calls).
        if ($citations !== []) {
            $this->addStep(
                $session,
                WidgetSessionStep::KIND_BOT_MESSAGE,
                args: [
                    'content' => $response->content,
                    'citations' => $this->compactCitations($citations),
                ],
                snapshotIn: $snapshot,
            );
        }

        $this->addStep(
            $session,
            WidgetSessionStep::KIND_TOOL_CALL,
            tool: $name,
            args: $args,
            snapshotIn: $snapshot,
            tokensIn: $response->promptTokens,
            tokensOut: $response->completionTokens,
            latency: $latency,
        );

        // F1.4 — un host tool lascia la sessione in attesa dell'esecuzione
        // FE-proxied verso l'app ospite (come un tool BE: WAITING_TOOL).
        $status = match (true) {
            $isHost => WidgetSession::STATUS_WAITING_TOOL,
            $name === 'ask_user' => WidgetSession::STATUS_WAITING_USER,
            $name === 'report_done' => WidgetSession::STATUS_COMPLETED,
            $name === 'report_blocked' => WidgetSession::STATUS_BLOCKED,
            default => WidgetSession::STATUS_WAITING_TOOL,
        };
        $this->resetErrors($session, $status);

        // F1.4 — `execution` è il marcatore canonico verso il FE (spec §3.3):
        // "host" = FE-proxied all'app ospite, "be" = /exec-tool AskMyDocs,
        // "fe" = executor DOM del widget. `is_be_tool` resta per retro-compat
        // (lo legge il widget JS attuale per instradare i tool BE).
        $isBeTool = ! $isHost && ($def['side'] ?? WidgetToolCatalog::SIDE_FE) === WidgetToolCatalog::SIDE_BE;
        $execution = match (true) {
            $isHost => 'host',
            $isBeTool => 'be',
            default => 'fe',
        };

        return [
            'session' => $this->sessionPayload($session),
            'type' => 'tool_call',
            'tool_call' => [
                'tool' => $name,
                'args' => $args,
                'confirmation_required' => (bool) ($def['confirm'] ?? false),
                'is_be_tool' => $isBeTool,
                'is_host_tool' => $isHost,
                'execution' => $execution,
            ],
            'bot_message' => $response->content !== '' ? $response->content : null,
            'citations' => $citations,
            'meta' => $this->turnMeta($response, $latency),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function finishBlocked(WidgetSession $session, string $reason, int $errors): array
    {
        $session->forceFill([
            'status' => WidgetSession::STATUS_BLOCKED,
            'blocked_reason' => $reason,
            'meta' => array_merge((array) $session->meta, ['consecutive_errors' => $errors]),
        ])->save();

        return [
            'session' => $this->sessionPayload($session),
            'type' => 'blocked',
            'reason' => $reason,
        ];
    }

    /**
     * Compone il system prompt del turno. Riceve la STESSA lista di host tool
     * già risolta in runTurn e passata all'LLM ($hostTools), così prompt e
     * tool list concordano: il template elenca esattamente i tool che il
     * modello può chiamare (niente ri-risoluzione divergente). Quando non ci
     * sono host tool il blocco di guida dominio non viene reso (R43: degrado
     * pulito, comportamento KITT/DOM invariato).
     *
     * @param  array<string, mixed>  $snapshot
     * @param  list<array<string, mixed>>  $hostTools  host tool risolti per il turno
     */
    private function buildSystemPrompt(array $snapshot, ?SearchResult $result, array $hostTools = [], bool $hasTools = true): string
    {
        $hasKb = $result !== null && ! $result->primary->isEmpty();

        // Solo name + description: è ciò che serve al modello per riconoscere
        // il tool nel prompt (gli stessi campi passati a wrapHostTools per l'LLM).
        $promptHostTools = array_map(static fn (array $t): array => [
            'name' => (string) $t['name'],
            'description' => is_string($t['description'] ?? null) ? $t['description'] : '',
        ], $hostTools);

        return view('prompts.widget_kitt', [
            'hasKb' => $hasKb,
            'hasTools' => $hasTools,
            'chunks' => $result?->primary ?? collect(),
            'expanded' => $result?->expanded ?? collect(),
            'rejected' => $result?->rejected ?? collect(),
            'snapshotJson' => $this->json($snapshot),
            'hasHostTools' => $promptHostTools !== [],
            'hostTools' => $promptHostTools,
        ])->render();
    }

    /**
     * Cronologia OpenAI-style dagli step persistiti (spec §10). Le tool_call /
     * tool_result sono rese come testo in messaggi assistant/user per la
     * massima compatibilità tra provider (niente pairing tool_call_id).
     *
     * @return list<array{role: string, content: string}>
     */
    private function buildMessages(WidgetSession $session): array
    {
        $messages = [];

        // #25 — seleziona SOLO le colonne usate da stepToMessage (niente longText
        // snapshot_in_json/snapshot_out_json/diagnostic_json) e limita in SQL agli
        // ultimi HISTORY_LIMIT step. Prima si caricavano TUTTI gli step con TUTTE
        // le colonne ad ogni turno → O(n²) su sessioni vicine al cap (100 step ×
        // snapshot multi-100KB) sul percorso pubblico per-visitatore.
        // NB: il limite è per STEP, non per messaggio, ma è equivalente: ogni kind
        // persistito (user_message/bot_message/tool_call/tool_result) produce
        // sempre un content NON vuoto in stepToMessage — non esistono step a
        // content vuoto che falserebbero il conteggio.
        $currentTurn = config('reasoning.enabled')
            ? $session->steps()->where('kind', WidgetSessionStep::KIND_USER_MESSAGE)->max('step_index') : null;
        $steps = $session->steps()
            ->select(['step_index', 'kind', 'tool', 'args_json'])
            ->when($currentTurn !== null, fn ($query) => $query->where('step_index', '>=', $currentTurn))
            ->orderByDesc('step_index')
            ->limit(self::HISTORY_LIMIT)
            ->get()
            ->reverse();

        foreach ($steps as $step) {
            if (config('reasoning.enabled') && $step->kind === WidgetSessionStep::KIND_BOT_MESSAGE) {
                continue; // The current authorized sources, not old assistant prose, supply facts.
            }
            [$role, $content] = $this->stepToMessage($step);
            if ($content !== '') {
                $messages[] = ['role' => $role, 'content' => $content];
            }
        }

        return $messages;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function stepToMessage(WidgetSessionStep $step): array
    {
        return match ($step->kind) {
            WidgetSessionStep::KIND_USER_MESSAGE => ['user', (string) data_get($step->args_json, 'content', '')],
            WidgetSessionStep::KIND_BOT_MESSAGE => ['assistant', (string) data_get($step->args_json, 'content', '')],
            WidgetSessionStep::KIND_TOOL_CALL => ['assistant', '[azione] '.(string) $step->tool.' '.$this->json($step->args_json ?? [])],
            WidgetSessionStep::KIND_TOOL_RESULT => ['user', $this->toolResultLine($step)],
            default => ['user', ''],
        };
    }

    private function toolResultLine(WidgetSessionStep $step): string
    {
        $ok = data_get($step->args_json, 'ok');
        $okText = $ok === false ? 'false' : 'true';

        // F1.5 — reinietta l'artifact come risultato del tool nel contesto LLM.
        // È la STESSA pipeline dei tool FE: lo step KIND_TOOL_RESULT è persistito
        // in runTurn da execTool/host/FE; qui viene reso come messaggio user per
        // l'LLM. I tool host (e BE) ritornano un `artifact` con i dati reali —
        // è quello che il modello deve vedere per continuare il ragionamento; i
        // tool FE DOM ritornano un `diagnostic` (esito dell'azione sul DOM).
        $payload = data_get($step->args_json, 'artifact');
        if ($payload === null) {
            $payload = data_get($step->args_json, 'diagnostic', []);
        }

        return '[risultato] '.(string) $step->tool.' ok='.$okText.' '.$this->json($payload);
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  array<string, mixed>|null  $diagnostic
     * @param  array<string, mixed>|null  $snapshotIn
     */
    private function addStep(
        WidgetSession $session,
        string $kind,
        string $tool = '',
        array $args = [],
        ?array $diagnostic = null,
        ?array $snapshotIn = null,
        ?int $tokensIn = null,
        ?int $tokensOut = null,
        ?int $latency = null,
    ): WidgetSessionStep {
        $nextIndex = (int) ($session->steps()->max('step_index') ?? -1) + 1;

        // M5.6 — PII mascherata PRIMA del salvataggio (difesa in profondità).
        $maskedArgs = $args !== [] ? $this->piiMasker->maskArray($args) : null;
        $maskedDiagnostic = $this->piiMasker->maskArray($diagnostic);
        $maskedSnapshot = $snapshotIn !== null
            ? $this->piiMasker->maskJsonString($this->json($snapshotIn))
            : null;

        $step = $session->steps()->create([
            'step_index' => $nextIndex,
            'kind' => $kind,
            'tool' => $tool !== '' ? $tool : null,
            'args_json' => $maskedArgs,
            'diagnostic_json' => $maskedDiagnostic,
            'snapshot_in_json' => $maskedSnapshot,
            'tokens_in' => $tokensIn,
            'tokens_out' => $tokensOut,
            'latency_ms' => $latency,
        ]);
        return $step;
    }

    private function resetErrors(WidgetSession $session, string $status): void
    {
        $session->forceFill([
            'status' => $status,
            'meta' => array_merge((array) $session->meta, ['consecutive_errors' => 0]),
        ])->save();
    }

    /**
     * @return list<string>
     */
    private function navigateAllowlist(WidgetSession $session): array
    {
        $origins = [];
        if (is_string($session->origin) && $session->origin !== '') {
            $origins[] = $session->origin;
        }
        $key = $session->widgetKey;
        if ($key !== null && is_array($key->allowed_origins)) {
            $origins = array_merge($origins, $key->allowed_origins);
        }

        return array_values(array_unique(array_map('strval', $origins)));
    }

    /**
     * F1.4 — Host tools ammessi per questo turno.
     *
     * Doppio gate (capability skill AND interruttore key):
     *  - se la skill non ha host_tools_enabled === true, il ramo
     *    snapshot.host_tools è ignorato del tutto (nessun host tool all'LLM);
     *  - se la widget key della sessione non ha host_tools_enabled === true,
     *    idem: il cliente ha l'interruttore operativo spento (gestito da UI
     *    admin) e gli host tools NON vanno passati all'LLM (degrada a
     *    solo-RAG/FE tools, nessuna eccezione).
     * La key è recuperata via la relazione tenant-aware $session->widgetKey
     * (BelongsToTenant su WidgetKey, stesso accesso usato in navigateAllowlist).
     * Lo snapshot è già stato validato/sanitizzato dal WidgetSnapshotValidator
     * (F1.3): ogni voce ha name valido ed execution === "host". Qui filtriamo
     * ancora per host_tools_allowlist (se presente): un host tool è ammesso se
     * il suo name inizia con uno dei prefissi/uguaglia un nome in allowlist.
     *
     * @param  array<string, mixed>  $manifest
     * @param  array<string, mixed>  $snapshot
     * @return list<array<string, mixed>>
     */
    private function resolveHostTools(array $manifest, array $snapshot, WidgetSession $session): array
    {
        if (($manifest['host_tools_enabled'] ?? null) !== true) {
            return [];
        }

        // Interruttore operativo per-cliente: la widget key deve avere il flag ON.
        $key = $session->widgetKey;
        if ($key === null || $key->host_tools_enabled !== true) {
            return [];
        }

        $hostTools = $snapshot['host_tools'] ?? null;
        if (! is_array($hostTools)) {
            return [];
        }

        $allowlist = array_values(array_filter((array) ($manifest['host_tools_allowlist'] ?? []), 'is_string'));

        $resolved = [];
        foreach ($hostTools as $tool) {
            if (! is_array($tool)) {
                continue;
            }
            $name = $tool['name'] ?? null;
            if (! is_string($name) || $name === '') {
                continue;
            }
            if (! $this->hostToolAllowed($name, $allowlist)) {
                continue;
            }
            $resolved[] = $tool;
        }

        return $resolved;
    }

    /**
     * Un host tool è ammesso se l'allowlist è vuota (nessun filtro) oppure se
     * il suo name inizia con uno dei prefissi/uguaglia un nome dell'allowlist.
     *
     * @param  list<string>  $allowlist
     */
    private function hostToolAllowed(string $name, array $allowlist): bool
    {
        if ($allowlist === []) {
            return true;
        }

        foreach ($allowlist as $prefix) {
            if ($prefix !== '' && str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Wrappa gli host tools nel formato function-calling OpenAI, identico a
     * WidgetToolCatalog::openAiTools(). Le definizioni host arrivano già con
     * name/description/parameters (contratto HTP); i campi extra (returns,
     * execution) non sono passati all'LLM.
     *
     * @param  list<array<string, mixed>>  $hostTools
     * @return list<array{type: string, function: array<string, mixed>}>
     */
    private function wrapHostTools(array $hostTools): array
    {
        $wrapped = [];
        foreach ($hostTools as $tool) {
            $parameters = is_array($tool['parameters'] ?? null)
                ? $tool['parameters']
                : ['type' => 'object', 'properties' => (object) []];

            $wrapped[] = [
                'type' => 'function',
                'function' => [
                    'name' => (string) $tool['name'],
                    'description' => is_string($tool['description'] ?? null) ? $tool['description'] : '',
                    'parameters' => $parameters,
                ],
            ];
        }

        return $wrapped;
    }

    /**
     * #7 — Il provider AI attivo espone il function-calling OpenAI-shape?
     *
     * Specchio di HostBridge::TOOL_CAPABLE_PROVIDERS (openai/openrouter) + 'fake'
     * (il FakeProvider emette tool_call scriptate per l'E2E agentico, R13).
     * Anthropic/Gemini/Regolo droppano `options.tools` e non popolano mai
     * AiResponse::toolCalls: senza questo gate il loop agentico cadrebbe in
     * SILENZIO su finishWithAnswer ad ogni turno (R43 OFF-path).
     */
    private function providerSupportsToolCalling(): bool
    {
        $provider = (string) (app(GlobalSettingsResolver::class)->value('ai.default') ?? 'openai');

        // ARCH — lista config-driven (config/widget.php › tool_calling_providers,
        // env WIDGET_TOOL_CALLING_PROVIDERS) invece di hardcoded: un operatore
        // che cabla un nuovo provider tool-capable lo aggiunge senza patchare il
        // codice. Default: openai/openrouter/fake (gli unici che oggi popolano
        // AiResponse::toolCalls).
        $capable = (array) config('widget.tool_calling_providers', ['openai', 'openrouter', 'fake']);

        return in_array($provider, $capable, true);
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function maxConsecutiveErrors(array $manifest): int
    {
        $v = data_get($manifest, 'default_policies.max_consecutive_errors', 3);

        return is_int($v) && $v > 0 ? $v : 3;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeArgs(string $json): array
    {
        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array{id: string, status: string}
     */
    private function sessionPayload(WidgetSession $session): array
    {
        return ['id' => (string) $session->public_session_id, 'status' => (string) $session->status];
    }

    /**
     * @return array{provider: string, model: string, latency_ms: int}
     */
    private function turnMeta(AiResponse $response, int $latency): array
    {
        return ['provider' => $response->provider, 'model' => $response->model, 'latency_ms' => $latency];
    }

    private function json(mixed $value): string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded !== false ? $encoded : '{}';
    }
}
