import { api } from '../../lib/api';
import type { AgentRunEvent } from '../../lib/agent-run-events';

/*
 * Chat HTTP layer. Thin typed wrappers over the existing Laravel
 * endpoints (see ConversationController / MessageController /
 * FeedbackController). No business logic here — that lives in the
 * TanStack Query hooks below + useChatMutation.
 */

/**
 * T2.7 / T2.1 — multi-dimension retrieval filters that the chat
 * composer threads into both `/api/kb/chat` (stateless) and
 * `/conversations/{id}/messages` (conversation flow). Mirrors
 * `App\Services\Kb\Retrieval\RetrievalFilters` on the BE byte-for-byte
 * (R20 — route contracts match FE payload shape). All keys are
 * optional and typed as `string[]` / `number[]` so an empty array
 * means "no constraint on this dimension"; an undefined / missing
 * key means the same thing — the BE treats both as "no filter".
 *
 * The BE applies these filters across:
 *   projectKeys     → chunk-level project_key WHERE-IN
 *   tagSlugs        → kb_tags pivot whereExists subquery
 *   sourceTypes     → document.source_type WHERE-IN
 *   canonicalTypes  → document.canonical_type WHERE-IN (pre-validated enum)
 *   docIds          → @mentioned docs. Default (kb.mentions.mode=boost):
 *                     a reranker boost that floats them to the top without
 *                     excluding other results. `filter` mode: document.id
 *                     WHERE-IN (hard restrict).
 *   folderGlobs     → fnmatch-with-** post-fetch filter via KbPath
 *   dateFrom/dateTo → document.indexed_at BETWEEN
 *   languages       → document.language WHERE-IN
 *
 * Field naming uses snake_case to match the JSON wire format —
 * backend's RetrievalFilters DTO uses `project_keys`, `tag_slugs`,
 * etc.; the FE state type stays consistent so the mapping is
 * `JSON.stringify(filterState)` with no transformation step.
 */
export interface FilterState {
    project_keys?: string[];
    tag_slugs?: string[];
    source_types?: string[];
    canonical_types?: string[];
    connector_types?: string[];
    doc_ids?: number[];
    collection_id?: number | null;
    folder_globs?: string[];
    date_from?: string | null;
    date_to?: string | null;
    languages?: string[];
}

export type LiveSourceKind = 'api' | 'mcp';

export interface LiveSourceOption {
    key: string;
    kind: LiveSourceKind;
    name: string;
    description: string | null;
    project_key: string | null;
    tool_count: number;
}

export interface LiveSourceCatalog {
    api: LiveSourceOption[];
    mcp: LiveSourceOption[];
}

/** Explicit per-turn allowlist. Empty arrays disable that live-source kind. */
export interface LiveSourceSelection {
    api: string[];
    mcp: string[];
}

/**
 * Returns true when EVERY filter dimension is empty / undefined.
 * Used by the composer to skip the `filters` payload key entirely
 * (BE accepts both omitted and empty equivalently per the
 * `effectiveProjectKey()` legacy fallback in KbChatRequest).
 */
export function isFilterStateEmpty(f: FilterState): boolean {
    return (
        (f.project_keys?.length ?? 0) === 0 &&
        (f.tag_slugs?.length ?? 0) === 0 &&
        (f.source_types?.length ?? 0) === 0 &&
        (f.canonical_types?.length ?? 0) === 0 &&
        (f.connector_types?.length ?? 0) === 0 &&
        (f.doc_ids?.length ?? 0) === 0 &&
        (f.collection_id == null) &&
        (f.folder_globs?.length ?? 0) === 0 &&
        (f.languages?.length ?? 0) === 0 &&
        (f.date_from == null) &&
        (f.date_to == null)
    );
}

/**
 * Counts the dimensions the user has actively constrained. Mirrors
 * the BE's `meta.filters_selected` semantic: a bool-coerced sum, not
 * a tally of values within a dimension. Used by the FilterBar to
 * render "5 filters selected" without an extra round-trip.
 */
export function countSelectedFilters(f: FilterState): number {
    return [
        (f.project_keys?.length ?? 0) > 0,
        (f.tag_slugs?.length ?? 0) > 0,
        (f.source_types?.length ?? 0) > 0,
        (f.canonical_types?.length ?? 0) > 0,
        (f.connector_types?.length ?? 0) > 0,
        (f.doc_ids?.length ?? 0) > 0,
        f.collection_id != null,
        (f.folder_globs?.length ?? 0) > 0,
        (f.languages?.length ?? 0) > 0,
        f.date_from != null,
        f.date_to != null,
    ].filter(Boolean).length;
}

/**
 * How much a session matters to its owner. The machine-readable value
 * is stable and never localized — the BE sends the label separately
 * when one is needed (R24).
 */
export type ConversationImportance = 'normal' | 'high' | 'critical';

export interface Conversation {
    id: number;
    title: string | null;
    project_key: string | null;
    /** Null = unfiled, which is also what deleting a folder leaves behind. */
    chat_folder_id: number | null;
    /**
     * Pin and archive are TIMESTAMPS on the way back but BOOLEANS on the
     * way in (see `organizeConversation`). The client must never invent a
     * date — it asks for the state and reads back when it happened.
     */
    pinned_at: string | null;
    archived_at: string | null;
    importance: ConversationImportance;
    created_at: string;
    updated_at: string;
}

/**
 * Which slice of the session list to fetch. Archived threads are
 * excluded server-side by default, so the plain list needs no flag.
 */
export type ConversationArchiveScope = 'active' | 'archived' | 'all';

/** Partial organisation change. Omitted fields are left untouched. */
export interface ConversationOrganizePayload {
    title?: string;
    chat_folder_id?: number | null;
    pinned?: boolean;
    archived?: boolean;
    importance?: ConversationImportance;
}

export interface MessageCitation {
    document_id: number | null;
    title: string;
    source_path: string | null;
    /** v8.8/W6 — canonical slug + project (null for non-canonical) for the Related panel. */
    slug?: string | null;
    project_key?: string | null;
    source_type?: string | null;
    /** v8.11/P10 — provenance tier of the cited page (auto-compiled vs human-vouched). */
    generation_source?: 'auto' | 'human';
    headings?: string[];
    chunks_used?: number;
    origin?: 'primary' | 'related' | 'rejected';
    chunks?: Array<{
        chunk_id?: string | number | null;
        heading?: string | null;
        snippet?: string | null;
        evidence_hash?: string | null;
    }>;
    claims?: Array<{
        text: string;
        quote: string;
        evidence_hash: string;
    }>;
}

/**
 * Full source text of a cited document, fetched on demand when the reader
 * opens a citation in the chat "source" modal. Mirrors
 * `KbDocumentPreviewController` byte-for-byte (R20). `content` is the document
 * reconstructed from its chunks in order — the exact text retrieval grounded
 * on — and is an empty string for a document with no chunks (empty state).
 */
export interface CitationDocument {
    document_id: number;
    title: string | null;
    source_path: string | null;
    slug: string | null;
    project_key: string | null;
    source_type: string | null;
    canonical_type: string | null;
    canonical_status: string | null;
    is_canonical: boolean;
    content: string;
}

export interface VerifiedAnswerBlock {
    section?: 'translation' | 'draft' | 'explanation';
    language?: string;
    text: string;
    sources: string[];
}

export interface VerifiedResearchObject {
    id: string;
    type: 'order' | 'return' | 'shipment';
    reference: string;
    data: Record<string, string | number>;
    sources: string[];
}

export interface MessageMetadata {
    session_interim?: boolean;
    grounding?: { status?: string; route?: string; reason?: string; verified_blocks?: VerifiedAnswerBlock[]; verified_objects?: VerifiedResearchObject[] };
    reply_to_user_message_id?: number;
    provider?: string;
    model?: string;
    prompt_tokens?: number;
    completion_tokens?: number;
    total_tokens?: number;
    // v8.16/W3 — authoritative SERVER-resolved cost of the turn (finops pricing
    // cascade), as a fixed-precision decimal string + ISO currency. Null when
    // finops metering is off. The FE renders these directly instead of computing
    // a cost client-side from static rates.
    cost?: string | null;
    cost_currency?: string | null;
    chunks_count?: number;
    latency_ms?: number;
    citations?: MessageCitation[];
    few_shot_count?: number;
    // Populated when the AI provider returns a reasoning trace.
    // MessageBubble renders these inside <ThinkingTrace>.
    reasoning_steps?: string[];
    // T3.5 — composite grounding score 0..100. Populated for assistant
    // turns since the v3.0 grounding tier; null on legacy rows + on
    // refusal payloads (where confidence=0 sits at the top level too).
    confidence?: number | null;
    // T3.3/T3.4 — refusal taxonomy tag. Stays English regardless of
    // user locale (machine-readable identifier the dashboard rolls up).
    // Possible values: 'no_relevant_context' | 'llm_self_refusal' |
    // 'retrieval_profile_required' | null.
    refusal_reason?: string | null;
    // v5.0/W2 — legacy AppMessage tool-call array (pre-SDK v6 wire
    // format). `message-shape-adapters.ts::getToolCalls()` normalises
    // these into `RenderableToolCall[]` for the chat UI. Items have an
    // open shape (LLM-providers diverge on field naming), so `unknown`
    // forces every reader through the normaliser.
    tool_calls?: unknown[];
    tool_sources?: ToolSource[];
    tool_references?: ToolSource[];
    retrieval_runner_up?: RunnerUpChunk[];
    runner_up_count?: number;
    counterfactual?: CounterfactualPanel[];
    counterfactual_count?: number;
    agent_artifact?: AgentTableArtifact | null;
    agent_selection?: AgentSelectionMetadata | null;
    agent_run_id?: string | null;
    agent_activity?: AgentRunEvent[];
    requires_selection?: boolean;
    locale?: string;
    /**
     * How many KB searches / MCP+API tool calls this agent run actually
     * attempted over its whole lifetime — see AgentResultProjector::
     * searchStats(). Rendered by SearchStatsBadge. Absent on non-agent
     * (legacy sync/stream) messages.
     */
    search_stats?: { kb_searches: number; tool_calls: number } | null;
}

export interface ToolSource {
    execution_id: number;
    tool: string;
    display_name?: string | null;
    kind?: string | null;
    retrieved_at?: string | null;
}

export interface ToolSourceDetail extends ToolSource {
    status: string;
    used_in_answer?: boolean;
    arguments: Record<string, unknown>;
    request: { method: string; url: string; query: Record<string, unknown>; headers: Record<string, unknown>; body: unknown } | null;
    response: unknown;
    complete: boolean | null;
    stop_reason: string | null;
    physical_requests: number;
    latency_ms: number | null;
}

export interface AgentSelectionDisplayField {
    key: string;
    label: string;
    value: string | number | boolean | null;
}

export interface AgentSelectionMetadata {
    source_message_id?: number | null;
    source_execution_id?: number | null;
    tool?: string | null;
    row_key: string;
    label: string;
    record: Record<string, unknown>;
    display?: {
        title?: string | null;
        fields?: AgentSelectionDisplayField[];
    } | null;
}

export interface AgentTableArtifactColumn {
    key: string;
    label: string;
}

export interface AgentTableArtifactRow {
    key: string;
    label: string;
    values: Record<string, string | number | boolean | null>;
}

export interface AgentTableArtifact {
    component_type: 'ui-data-table';
    interaction_mode: 'view' | 'selection';
    source_execution_id: number | null;
    tool: string | null;
    title: string;
    columns: AgentTableArtifactColumn[];
    rows: AgentTableArtifactRow[];
    total_rows: number;
    truncated: boolean;
}

export interface AgentSelectionRequest {
    message_id: number;
    row_key: string;
}

export interface Message {
    id: number;
    role: 'user' | 'assistant';
    content: string;
    metadata: MessageMetadata | null;
    rating: 'positive' | 'negative' | null;
    created_at: string;
    // T3.5 — top-level mirrors of the same metadata fields. The BE
    // populates BOTH so the FE can render the badge without digging
    // through metadata. Null on legacy rows + on user turns.
    confidence?: number | null;
    refusal_reason?: string | null;
}

export interface AgentRunLink {
    id: string;
    status: string;
    locale: string;
    events_url: string;
    cancel_url: string;
    continue_url: string;
}

export interface AgentRunReference {
    concurrent_session?: boolean;
    run_id: string;
    status: string;
    locale: string;
    events_url: string;
    cancel_url: string;
    continue_url: string;
}

export interface AgentTurnStarted extends AgentRunReference {
    user_message: Message;
}

export interface ConversationActivity {
    conversation_id: number;
    last_read_message_id: number;
    latest_reply: { message_id: number; created_at: string } | null;
    run: (AgentRunReference & { confirmation: { physicalExtension: number; logicalExtension: number } | null }) | null;
    runs?: NonNullable<ConversationActivity['run']>[];
}

export interface RealtimeAgentConnection {
    session_id: string;
    provider: string;
    connection: Record<string, unknown>;
    state: Record<string, unknown> & {
        session: Record<string, unknown> & { id: string; revision: number; status: string };
    };
    conversation_id: number;
    busy_message?: string;
    tool_timeout_seconds?: number;
    expires_at: string;
}

export interface RunnerUpChunk {
    chunk_id: number;
    project_key: string | null;
    heading_path?: string | null;
    chunk_text?: string | null;
    vector_score?: number | null;
    reason?: string | null;
    document?: {
        id?: number | null;
        title?: string | null;
        source_path?: string | null;
        source_type?: string | null;
    } | null;
}

export interface CounterfactualPanel {
    project_key: string;
    top_chunks: RunnerUpChunk[];
}

export interface ChatCollectionOption {
    id: number;
    name: string;
}

export interface ConversationDebugTranscriptDownload {
    blob: Blob;
    filename: string;
}

function filenameFromContentDisposition(header: string | undefined, fallback: string): string {
    const match = header?.match(/filename\*?=(?:UTF-8''|\")?([^;\"]+)/i);
    if (!match?.[1]) {
        return fallback;
    }

    try {
        return decodeURIComponent(match[1].trim());
    } catch {
        return match[1].trim();
    }
}

export const chatApi = {
    async listActivity(tenantId: string): Promise<ConversationActivity[]> {
        const { data } = await api.get<ConversationActivity[]>('/conversations/activity', {
            headers: { 'X-Tenant-Id': tenantId },
        });
        return data;
    },

    async markConversationRead(conversationId: number, messageId: number, tenantId?: string): Promise<{ last_read_message_id: number }> {
        const { data } = await api.post<{ last_read_message_id: number }>(`/conversations/${conversationId}/read`,
            { message_id: messageId }, tenantId ? { headers: { 'X-Tenant-Id': tenantId } } : undefined);
        return data;
    },
    async listConversations(
        scope: ConversationArchiveScope = 'active',
    ): Promise<Conversation[]> {
        const { data } = await api.get<Conversation[]>('/conversations', {
            // `active` is the server default, so the plain list stays a
            // bare GET and the existing cache entry is unchanged.
            params: scope === 'active' ? undefined : { archived: scope === 'all' ? 'all' : 1 },
        });
        return data;
    },

    /**
     * Apply a partial organisation change: file/unfile, pin, archive,
     * flag importance, rename.
     *
     * One endpoint rather than five, because the BE applies whichever
     * fields are present — and an EMPTY payload is a 422 there, not a
     * silent no-op, so callers must send something.
     */
    async organizeConversation(
        id: number,
        payload: ConversationOrganizePayload,
    ): Promise<Conversation> {
        const { data } = await api.patch<Conversation>(`/conversations/${id}`, payload);
        return data;
    },

    async createConversation(projectKey: string | null): Promise<Conversation> {
        const { data } = await api.post<Conversation>('/conversations', {
            project_key: projectKey,
        });
        return data;
    },

    async renameConversation(id: number, title: string): Promise<Conversation> {
        const { data } = await api.patch<Conversation>(`/conversations/${id}`, { title });
        return data;
    },

    async deleteConversation(id: number): Promise<void> {
        await api.delete(`/conversations/${id}`);
    },

    async generateTitle(id: number): Promise<{ title: string }> {
        const { data } = await api.post<{ title: string }>(`/conversations/${id}/generate-title`);
        return data;
    },

    /**
     * Super-admin-only forensic export for the active conversation. The API
     * returns a JSON attachment rather than a browser navigation so the SPA's
     * authenticated Axios client keeps the active tenant header on the call.
     */
    async downloadDebugTranscript(conversationId: number): Promise<ConversationDebugTranscriptDownload> {
        const response = await api.get(
            `/api/admin/conversations/${conversationId}/debug-transcript`,
            { responseType: 'blob' },
        );
        const fallback = `chat-debug-${conversationId}.json`;

        return {
            blob: response.data as Blob,
            filename: filenameFromContentDisposition(
                response.headers['content-disposition'],
                fallback,
            ),
        };
    },

    async listMessages(conversationId: number, tenantId?: string): Promise<Message[]> {
        const { data } = await api.get<Message[]>(`/conversations/${conversationId}/messages`, tenantId ? { headers: { 'X-Tenant-Id': tenantId } } : undefined);
        return data;
    },

    async fetchToolSource(conversationId: number, messageId: number, executionId: number, tenantId?: string | null): Promise<ToolSourceDetail> {
        const { data } = await api.get<ToolSourceDetail>(
            `/conversations/${conversationId}/messages/${messageId}/tool-sources/${executionId}`,
            tenantId ? { headers: { 'X-Tenant-Id': tenantId } } : undefined,
        );
        return data;
    },

    async sendMessage(
        conversationId: number,
        content: string,
        filters?: FilterState,
    ): Promise<Message> {
        // T2.7 — `filters` is omitted from the payload when empty so
        // the BE's effectiveProjectKey() legacy fallback works
        // unchanged for callers that don't surface the filter UI yet.
        const payload = filters && !isFilterStateEmpty(filters)
            ? { content, filters }
            : { content };
        const { data } = await api.post<Message>(`/conversations/${conversationId}/messages`, payload);
        return data;
    },

    async startAgentTurn(
        conversationId: number,
        content: string,
        filters?: FilterState,
        mcpAppId?: string,
        selection?: AgentSelectionRequest,
        liveSources?: LiveSourceSelection,
        depth?: number,
        tenantId?: string,
    ): Promise<AgentTurnStarted> {
        const payload: { content: string; filters?: FilterState; mcp_app_id?: string; selection?: AgentSelectionRequest; live_sources?: LiveSourceSelection; depth?: number } = { content };
        if (filters && !isFilterStateEmpty(filters)) {
            payload.filters = filters;
        }
        if (mcpAppId && /^[0-9A-HJKMNP-TV-Z]{26}$/.test(mcpAppId)) {
            payload.mcp_app_id = mcpAppId;
        }
        if (selection) {
            payload.selection = selection;
        }
        if (liveSources) {
            payload.live_sources = liveSources;
        }
        // "Investigation depth" (1-5). Omitted when it's the server default
        // (3) so a client that never touches the control sends a payload
        // byte-identical to before this knob existed.
        if (depth !== undefined && depth !== 3) {
            payload.depth = depth;
        }
        const { data } = await api.post<AgentTurnStarted>(
            `/conversations/${conversationId}/messages/agent`,
            payload,
            tenantId ? { headers: { 'X-Tenant-Id': tenantId } } : undefined,
        );

        return data;
    },

    async startRealtimeAgent(
        conversationId: number,
        filters?: FilterState,
        liveSources?: LiveSourceSelection,
    ): Promise<RealtimeAgentConnection> {
        const payload: { filters?: FilterState; live_sources?: LiveSourceSelection } = {};
        if (filters && !isFilterStateEmpty(filters)) payload.filters = filters;
        if (liveSources) payload.live_sources = liveSources;
        const { data } = await api.post<RealtimeAgentConnection>(
            `/conversations/${conversationId}/realtime-agent`,
            payload,
        );

        return data;
    },

    async listLiveSources(projectKey?: string | null): Promise<LiveSourceCatalog> {
        const { data } = await api.get<{ data: LiveSourceCatalog }>('/api/chat/live-sources', {
            params: projectKey ? { project_key: projectKey } : undefined,
        });
        return data.data;
    },

    async cancelAgentRun(url: string, tenantId?: string): Promise<void> {
        await api.post(url, undefined, tenantId ? { headers: { 'X-Tenant-Id': tenantId } } : undefined);
    },

    async continueAgentRun(
        url: string,
        physicalExtension: number,
        logicalExtension = 0,
        tenantId?: string,
    ): Promise<void> {
        await api.post(url, {
            physical_extension: physicalExtension,
            logical_extension: logicalExtension,
        }, tenantId ? { headers: { 'X-Tenant-Id': tenantId } } : undefined);
    },

    async listCollections(): Promise<ChatCollectionOption[]> {
        const { data } = await api.get<{ data: ChatCollectionOption[] }>('/api/kb/collections');
        return data.data;
    },

    /**
     * Full source text of a cited document for the "open source" modal. Scoped
     * server-side to the reader's tenant + AccessScope, so a citation can only
     * ever open a document the reader is allowed to see.
     */
    async fetchCitationDocument(documentId: number): Promise<CitationDocument> {
        const { data } = await api.get<CitationDocument>(`/api/kb/documents/${documentId}/preview`);
        return data;
    },

    async rateMessage(
        conversationId: number,
        messageId: number,
        rating: 'positive' | 'negative',
    ): Promise<{ rating: 'positive' | 'negative' | null }> {
        const { data } = await api.post<{ rating: 'positive' | 'negative' | null }>(
            `/conversations/${conversationId}/messages/${messageId}/feedback`,
            { rating },
        );
        return data;
    },

    async sendChunkFeedback(
        chunkId: number,
        signal: 'should_have_cited' | 'not_relevant',
    ): Promise<{ chunk_id: number; signal: string }> {
        const { data } = await api.post<{ chunk_id: number; signal: string }>('/api/kb/feedback', {
            chunk_id: chunkId,
            signal,
        });
        return data;
    },

    /**
     * v4.5/W7 Tier 1 — fork the conversation at the given message id.
     * The new conversation contains every message up to AND INCLUDING
     * the named one. Returns the fresh conversation row so the FE can
     * navigate to it immediately. The copied message ids are also
     * returned in case the caller wants to highlight them.
     */
    async branchFromMessage(
        conversationId: number,
        messageId: number,
    ): Promise<{ conversation: Conversation; copied_message_ids: number[] }> {
        const { data } = await api.post<{
            conversation: Conversation;
            copied_message_ids: number[];
        }>(`/conversations/${conversationId}/branch-from-message/${messageId}`);
        return data;
    },

    /**
     * v4.5/W7 Tier 1 #4 — inline user-message edit: delete the message
     * being edited AND all subsequent messages from the DB so the BE
     * history window re-runs from the edit point when `sendMessage()`
     * fires next. Returns the count of deleted rows for diagnostics.
     *
     * R20: the BE is authoritative for conversation history; client-only
     * cache truncation via `chat.setMessages()` is NOT sufficient because
     * `MessageStreamController` / `MessageController` load history from
     * `$conversation->messages()`, not from the client-sent payload.
     */
    async truncateMessagesFrom(
        conversationId: number,
        messageId: number,
    ): Promise<{ deleted_count: number }> {
        const { data } = await api.delete<{ deleted_count: number }>(
            `/conversations/${conversationId}/messages-from/${messageId}`,
        );
        return data;
    },

    /**
     * v4.5/W7 Tier 2 — 3 follow-up question suggestions for the most
     * recent assistant turn. Best-effort — the BE returns
     * `{suggestions: []}` on any provider failure so the FE pill bar
     * simply doesn't render.
     */
    async suggestedFollowups(conversationId: number): Promise<string[]> {
        const { data } = await api.post<{ suggestions: string[] }>(
            `/conversations/${conversationId}/suggested-followups`,
        );
        return Array.isArray(data?.suggestions) ? data.suggestions : [];
    },
};

/**
 * v8.8.3 — stateless answer shape returned by `POST /api/kb/chat`. Mirrors
 * `KbChatController::buildSuccessResponse()` / `refusalResponse()` — the same
 * envelope for grounded and refused turns (R27 shape-uniform). The anonymous
 * chat view consumes this directly; nothing is persisted.
 */
export interface AnonymousChatMeta {
    provider: string | null;
    model: string | null;
    chunks_used: number;
    primary_count: number;
    latency_ms: number;
    [key: string]: unknown;
}

export interface AnonymousChatAnswer {
    answer: string;
    citations: MessageCitation[];
    confidence: number;
    refusal_reason: string | null;
    meta: AnonymousChatMeta;
}

export const anonymousChatApi = {
    /**
     * Capability probe — `{ enabled }` reflects `kb.anonymous_chat.enabled`.
     *
     * R14: a malformed 200 (missing / non-boolean `enabled`) is a schema/API
     * bug, NOT the deliberate OFF state — throw so React Query surfaces it as
     * an error and the view renders its error landing, instead of coercing it
     * to `false` and silently showing "disabled".
     */
    async config(): Promise<{ enabled: boolean }> {
        const { data } = await api.get<{ enabled: boolean }>('/api/kb/chat/anonymous-config');
        if (typeof data?.enabled !== 'boolean') {
            throw new Error('Malformed anonymous-chat config response: `enabled` is not a boolean.');
        }
        return { enabled: data.enabled };
    },

    /**
     * Send one anonymous turn. The BE force-masks PII before retrieval / LLM /
     * log, never persists a conversation, and logs only minimally — see
     * KbChatController. Anonymous chat carries no project scope of its own (no
     * `project_key` is ever sent); `filters` is the only retrieval-scoping
     * surface and is omitted from the payload entirely when empty so the
     * request shape stays minimal.
     */
    async send(question: string, filters?: FilterState): Promise<AnonymousChatAnswer> {
        const payload: Record<string, unknown> = { question, anonymous: true };
        if (filters && !isFilterStateEmpty(filters)) {
            payload.filters = filters;
        }
        const { data } = await api.post<AnonymousChatAnswer>('/api/kb/chat', payload);
        return data;
    },
};

/**
 * v4.5/W7 Tier 1 — cost-rate lookup table. Fetched once per session
 * via TanStack Query and consumed by the token/cost meter on every
 * assistant bubble. Shape mirrors `config/ai.php::cost_rates`.
 */
export interface CostRate {
    input: number;
    output: number;
}

export type CostRateTable = Record<string, Record<string, CostRate>>;

export const chatCostApi = {
    async fetchRates(): Promise<CostRateTable> {
        const { data } = await api.get<{ rates: CostRateTable }>('/api/chat/cost-rates');
        return data?.rates ?? {};
    },
};

/**
 * Compute the per-turn USD cost from the persisted token counts +
 * the rate table. Returns `null` when the provider/model has no rate
 * (or the tokens are missing) so the FE can render `—` instead of `$0`.
 */
export function computeMessageCost(
    rates: CostRateTable,
    provider: string | undefined,
    model: string | undefined,
    promptTokens: number | undefined,
    completionTokens: number | undefined,
): number | null {
    if (!provider || !model) {
        return null;
    }
    const providerRates = rates[provider];
    if (!providerRates) {
        return null;
    }
    const rate = providerRates[model] ?? providerRates.default;
    if (!rate) {
        return null;
    }
    const inputCost = ((promptTokens ?? 0) / 1_000_000) * rate.input;
    const outputCost = ((completionTokens ?? 0) / 1_000_000) * rate.output;
    return inputCost + outputCost;
}

/**
 * T2.9-FE — saved filter presets CRUD.
 *
 * Endpoint surface (T2.9-BE shipped — see ChatFilterPresetController):
 *   GET    /api/chat-filter-presets         → list current user's presets
 *   POST   /api/chat-filter-presets         → create { name, filters }
 *   PUT    /api/chat-filter-presets/{id}    → update { name, filters }
 *   DELETE /api/chat-filter-presets/{id}    → 204
 *
 * Per-user authorization is enforced by the BE — cross-user IDs surface
 * as 404. The FE never has to reason about other users' presets.
 *
 * Wire format wraps the rows in `{ data: [...] }` to match the rest of
 * the v3.0 list endpoints; the FE unwraps consistently.
 */

export interface ChatFilterPreset {
    id: number;
    name: string;
    filters: FilterState;
    created_at?: string;
    updated_at?: string;
}

export const chatFilterPresetsApi = {
    async list(): Promise<ChatFilterPreset[]> {
        const { data } = await api.get<{ data: ChatFilterPreset[] }>('/api/chat-filter-presets');
        return data.data;
    },

    async create(name: string, filters: FilterState): Promise<ChatFilterPreset> {
        const { data } = await api.post<{ data: ChatFilterPreset }>(
            '/api/chat-filter-presets',
            { name, filters },
        );
        return data.data;
    },

    async update(id: number, name: string, filters: FilterState): Promise<ChatFilterPreset> {
        const { data } = await api.put<{ data: ChatFilterPreset }>(
            `/api/chat-filter-presets/${id}`,
            { name, filters },
        );
        return data.data;
    },

    async delete(id: number): Promise<void> {
        await api.delete(`/api/chat-filter-presets/${id}`);
    },
};
