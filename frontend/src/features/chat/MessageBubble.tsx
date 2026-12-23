import { useState, type ReactNode } from 'react';
import { useUiTranslation } from '../../lib/ui-locale';
import { Button } from '../../components/Button';
import { Icon } from '../../components/Icons';
import { VerifiedAnswerBody } from './VerifiedAnswerBody';
import { answerBlocks, type TurnSource } from './verified-turn';
import { CitationsPopover } from './CitationsPopover';
import { ToolSourceModal } from './ToolSourceModal';
import type { ToolSource } from './chat.api';
import { RelatedPanel } from './RelatedPanel';
import { ConfidenceBadge } from './ConfidenceBadge';
import { SearchStatsBadge } from './SearchStatsBadge';
import { RefusalNotice } from './RefusalNotice';
import { ThinkingTrace } from './ThinkingTrace';
import { MessageActions } from './MessageActions';
import { FeedbackButtons } from './FeedbackButtons';
import { TokenCostMeter } from './TokenCostMeter';
import { UserMessageEditor } from './UserMessageEditor';
import { RetrievalRunnerUpPanel } from './RetrievalRunnerUpPanel';
import { CounterfactualPanel } from './CounterfactualPanel';
import {
    getAgentActivity,
    getAgentArtifact,
    getAgentSelection,
    getCitations,
    getConfidence,
    getCounterfactual,
    getMessageId,
    getReasoningSteps,
    getRefusalBody,
    getRefusalReason,
    getRunnerUp,
    getTextContent,
    getToolCalls,
    getToolSources,
    isUiMessage,
    type RenderableMessage,
} from './message-shape-adapters';
import { ToolCallBubble } from './tool-call-renderer/ToolCallBubble';
import { AgentTableArtifact, type AgentArtifactSelection } from './AgentTableArtifact';
import { AgentSelectionReceipt } from './AgentSelectionReceipt';

export interface MessageBubbleProps {
    conversationId: number;
    /**
     * Accepts BOTH the legacy AppMessage (TanStack cache + persisted
     * server row) AND the SDK UIMessage (delivered by useChat() over
     * the W3.1 SSE endpoint). All renderer reads go through the
     * adapter functions so the DOM contract stays byte-identical
     * between the two shapes.
     */
    message: RenderableMessage;
    projectKey?: string | null;
    streaming?: boolean;
    activityInfo?: ReactNode;
    researchComplete?: boolean;
    researchActive?: boolean;
    orderLookup?: ReactNode;
    turnSources?: Map<string, TurnSource>;
    groupedInterim?: boolean;
    onShowDetails?: () => void;
    /**
     * v4.5/W7 Tier 1 #2 — assistant-only. Wired by the parent
     * (ChatView) for the LAST assistant turn to `chat.regenerate()`.
     */
    onRegenerate?: () => void;
    /**
     * v4.5/W7 Tier 1 #3 — assistant-only. Wired by the parent for any
     * assistant turn. Forks the conversation at this reply.
     */
    onBranch?: () => void;
    /**
     * v4.5/W7 Tier 1 #4 — user-only. Wired by the parent for any user
     * turn. Replaces the bubble with an inline textarea + Save/Cancel.
     * Save calls `onEditSubmit(newText)`; Cancel restores the original.
     */
    onEditSubmit?: (newContent: string) => void | Promise<void>;
    showCounterfactual?: boolean;
    /**
     * Click handler for a citation chip — opens the cited KB document.
     * Wired by ChatView (admin-gated). Forwarded to CitationsPopover.
     */
    onOpenSource?: (citation: import('./chat.api').MessageCitation) => void;
    onMcpAppMessage?: (content: string, appId: string) => Promise<void>;
    onAgentArtifactSelection?: (selection: AgentArtifactSelection) => Promise<void>;
}

/**
 * Single turn in the thread. User turns render as a right-aligned
 * speech bubble; assistant turns render full-width with (optional)
 * ThinkingTrace, Markdown body, Citations strip, and the action row
 * (copy + rate + graph + provider meta).
 *
 * R11: `data-testid="chat-message-<id>"`, `data-role` on every entry.
 *
 * Copilot #7 fix: the thinking-trace source is `metadata.reasoning_steps`
 * (populated when the AI provider returns a reasoning trace). When the
 * field is absent the component is intentionally skipped — no more
 * `undefined ? undefined : undefined` dead code that made the trace
 * unreachable even for providers that supply it.
 *
 * v4.0/W3.2: citation / refusal / confidence / reasoning reads go
 * through `message-shape-adapters` so the renderer can ALSO accept the
 * SDK `UIMessage` shape after the bigger swap commit lands. Today the
 * `message` prop still types as the legacy `Message`, so the adapter
 * exercises only the AppMessage branch — but the DOM contract is
 * unchanged.
 */
export function MessageBubble({
    conversationId,
    message,
    projectKey,
    streaming = false,
    activityInfo,
    researchComplete = false,
    researchActive = false,
    orderLookup,
    turnSources,
    groupedInterim = false,
    onShowDetails,
    onRegenerate,
    onBranch,
    onEditSubmit,
    showCounterfactual = true,
    onOpenSource,
    onMcpAppMessage,
    onAgentArtifactSelection,
}: MessageBubbleProps): ReactNode {
    const { t, locale } = useUiTranslation();
    const isUser = message.role === 'user';
    const thinking = getReasoningSteps(message);
    const messageId = getMessageId(message);
    const textContent = getTextContent(message);
    const agentSelection = getAgentSelection(message);
    const messageLocale = !isUiMessage(message) && typeof message.metadata?.locale === 'string'
        ? message.metadata.locale
        : 'en';
    const [editing, setEditing] = useState(false);
    const [openToolSource, setOpenToolSource] = useState<ToolSource | null>(null);

    if (isUser) {
        if (editing && onEditSubmit) {
            return (
                <UserMessageEditor
                    messageId={String(messageId)}
                    initialValue={textContent}
                    onCancel={() => setEditing(false)}
                    onSubmit={async (newText) => {
                        await onEditSubmit(newText);
                        setEditing(false);
                    }}
                />
            );
        }
        return (
            <div
                data-testid={`chat-message-${messageId}`}
                data-role="user"
                className="popin chat-user-row"
            >
                {/*
                  * Edit affordance sits OUTSIDE the bubble, to its left
                  * (the bubble is right-aligned) and vertically centred,
                  * instead of floating over the top-right corner. It is
                  * hidden until the row is hovered or a descendant is
                  * focused (`.chat-user-edit` in tokens.css) so it stays
                  * keyboard-reachable without cluttering the thread.
                  */}
                {onEditSubmit && !streaming && !agentSelection && (
                    <Button
                        variant="quiet"
                        size="sm"
                        iconOnly
                        className="chat-user-edit"
                        data-testid={`chat-message-${messageId}-edit`}
                        onClick={() => setEditing(true)}
                        aria-label="Edit your message"
                        title="Edit your message"
                    >
                        <Icon.Edit size={12} />
                    </Button>
                )}
                <div
                    data-selection-receipt={agentSelection ? 'true' : undefined}
                    className="chat-user-bubble"
                >
                    {agentSelection
                        ? <AgentSelectionReceipt selection={agentSelection} locale={messageLocale} />
                        : textContent}
                </div>
            </div>
        );
    }

    // `meta` carries the provider-meta tail (model, latency, token
    // count) used in the action-row footer. The legacy AppMessage
    // exposes this on `metadata`; the SDK UIMessage's `metadata` slot
    // has different semantics (generic typed metadata, not the
    // AskMyDocs MessageMetadata shape) so we read it ONLY for the
    // legacy branch. The streaming flow renders without provider meta
    // until the BE persists the message and TanStack invalidates →
    // refetches the legacy shape.
    const meta = isUiMessage(message) ? {} : (message.metadata ?? {});
    const citations = getCitations(message);
    const toolSources = typeof messageId === 'number' ? getToolSources(message) : [];
    if (meta.session_interim) {
        const verified = meta.grounding?.route === 'verified_research';
        const displaySources = citations.length > 0 || toolSources.length > 0;
        const body = <div data-testid={`chat-message-${messageId}-body`} className="chat-research-update-body">
            <VerifiedAnswerBody message={message} projectKey={projectKey} sources={turnSources} onOpenSource={onOpenSource} onOpenToolSource={typeof messageId === 'number' ? setOpenToolSource : undefined} />
        </div>;
        const sources = displaySources && (
            <details className="chat-research-update-details">
                <summary>{t('Sources')} · {citations.length + toolSources.length}</summary>
                <CitationsPopover citations={citations} onOpenSource={onOpenSource}
                    toolSources={toolSources} onOpenToolSource={setOpenToolSource} turnSources={turnSources} />
            </details>
        );
        return (
            <div data-testid={`chat-message-${messageId}`} data-role="assistant" data-interim="true" className={groupedInterim ? "chat-research-update grouped" : "chat-research-update"}>
                {groupedInterim ? <>{body}{!answerBlocks(message) && sources}</> : verified && researchComplete ? (
                    <details className="chat-research-update-details">
                        <summary>{t('Verified findings from the research')}</summary>
                        {body}
                        {sources}
                    </details>
                ) : (
                    <>
                        <div className="chat-research-update-label">{t(verified
                            ? (researchActive ? 'Verified information · research continues' : 'Research update · verified')
                            : 'Research update')}</div>
                        {verified ? body : (
                            <details className="chat-research-update-details">
                                <summary>{t('Retrieved information')}</summary>
                                {body}
                            </details>
                        )}
                        {sources}
                    </>
                )}
                {openToolSource && typeof messageId === 'number' && (
                    <ToolSourceModal source={openToolSource} conversationId={conversationId} messageId={messageId}
                        onClose={() => setOpenToolSource(null)} />
                )}
            </div>
        );
    }


    // T3.5 — confidence + refusal_reason live at BOTH the top level
    // and in metadata for AppMessage; getRefusalReason / getConfidence
    // encapsulate the precedence rule (top-level wins) and the
    // SDK-shape branch (read from `data-refusal` / `data-confidence`
    // parts respectively).
    const refusalReason = getRefusalReason(message);
    const confidence = getConfidence(message);
    const isRefusal = refusalReason != null;
    const toolCalls = getToolCalls(message);
    const hasPersistedActivity = getAgentActivity(message).length > 0;
    const visibleToolCalls = hasPersistedActivity
        ? toolCalls.filter((toolCall) => toolCall.status !== 'ok' || toolCall.app != null)
        : toolCalls;
    const runnerUp = getRunnerUp(message);
    const counterfactual = getCounterfactual(message);
    const agentArtifact = getAgentArtifact(message);

    return (
        <div
            data-testid={`chat-message-${messageId}`}
            data-role="assistant"
            data-refusal-reason={refusalReason ?? ''}
            className="popin chat-assistant-row"
        >
            <span
                className="chat-agent-avatar"
                data-testid="chat-agent-avatar"
                data-agent-mark="sparkles"
                aria-hidden="true"
            >
                <Icon.Sparkles size={15} />
            </span>
            <div style={{ flex: 1, minWidth: 0 }}>
                {thinking && <ThinkingTrace steps={thinking} />}
                {visibleToolCalls.length > 0 && (
                    <div data-testid={`chat-message-${messageId}-tool-calls`}>
                        {visibleToolCalls.map((toolCall) => (
                            <ToolCallBubble
                                key={toolCall.id}
                                toolCall={toolCall}
                                conversationId={conversationId}
                                onMcpAppMessage={onMcpAppMessage}
                            />
                        ))}
                    </div>
                )}
                {isRefusal ? (
                    // For UIMessage refusals, the body is in the
                    // `data-refusal` payload (NO text-delta on the
                    // refusal path per W3.1 BE design). For AppMessage
                    // refusals, both `getRefusalBody` and `getTextContent`
                    // resolve to the same `m.content`. Either way,
                    // prefer the dedicated helper.
                    <RefusalNotice body={getRefusalBody(message) ?? textContent} reason={refusalReason ?? 'unknown'} />
                ) : (
                    <div
                        data-testid={`chat-message-${messageId}-body`}
                        className="chat-message-body"
                    >
                        <VerifiedAnswerBody message={message} projectKey={projectKey} sources={turnSources} onOpenSource={onOpenSource} onOpenToolSource={typeof messageId === 'number' ? setOpenToolSource : undefined} />
                        {streaming && <span className="caret" />}
                    </div>
                )}
                {orderLookup}
                {!streaming && !isRefusal && agentArtifact && typeof messageId === 'number' && (
                    <AgentTableArtifact
                        artifact={agentArtifact}
                        messageId={messageId}
                        locale={typeof meta.locale === 'string' ? meta.locale : 'en'}
                        onSelect={onAgentArtifactSelection}
                    />
                )}
                {/*
                  * Citations are skipped on the refusal path — the BE
                  * always sends an empty citations array there, but
                  * guarding here protects against a future regression
                  * that surfaces stale citations under a refusal body.
                  */}
                {!streaming && !isRefusal && (!onShowDetails || !answerBlocks(message)?.some((block) => block.sources.length > 0)) && (citations.length > 0 || toolSources.length > 0) && (
                    <CitationsPopover citations={citations} onOpenSource={onOpenSource}
                        toolSources={toolSources} onOpenToolSource={setOpenToolSource} turnSources={turnSources} />
                )}
                {openToolSource && typeof messageId === 'number' && (
                    <ToolSourceModal source={openToolSource} conversationId={conversationId} messageId={messageId}
                        onClose={() => setOpenToolSource(null)} />
                )}
                {/* v8.8/W6 — Related graph panel for the cited CANONICAL docs.
                    Derives slugs + project from the citations themselves; the
                    panel renders nothing when no citation is canonical. */}
                {!streaming && !isRefusal && (
                    <RelatedPanel
                        projectKey={citations.find((c) => c.slug && c.project_key)?.project_key ?? null}
                        slugs={citations.map((c) => c.slug).filter((s): s is string => !!s)}
                    />
                )}
                {!streaming && (
                    <RetrievalRunnerUpPanel rows={runnerUp} />
                )}
                {!streaming && (
                    <CounterfactualPanel rows={counterfactual} enabled={showCounterfactual} />
                )}
                {!streaming && (
                    <div className="chat-message-footer">
                        <div className="chat-message-controls">
                            {activityInfo}
                            {onShowDetails && <Button variant="quiet" size="sm" onClick={onShowDetails}>{locale === 'it' ? 'Dettagli' : 'Details'}</Button>}
                            <MessageActions
                                content={textContent}
                                hideCopy={answerBlocks(message)?.some((block) => block.section === 'draft')}
                                onRegenerate={onRegenerate}
                                onBranch={onBranch}
                            />
                            {/*
                              * FeedbackButtons posts to
                              * /conversations/{conv}/messages/{id}/feedback (see
                              * `chatApi.rateMessage()`) which requires a numeric
                              * persisted id. SDK UIMessage carries a string id
                              * during the window between stream-finish and the
                              * TanStack invalidation that swaps the cached
                              * UIMessage for the persisted AppMessage. Hide the
                              * buttons in that transient state — they reappear
                              * once the refetch lands the canonical row.
                              */}
                            {typeof messageId === 'number' && !isUiMessage(message) && (
                                <FeedbackButtons
                                    conversationId={conversationId}
                                    messageId={messageId}
                                    initialRating={message.rating}
                                />
                            )}
                        </div>
                        <div className="chat-message-metadata">
                            {meta.grounding?.route === 'verified_research' && meta.grounding.reason === 'verified_findings_fallback' && (
                                <span className="chat-message-meta">{t('Verified findings · final synthesis incomplete')}</span>
                            )}
                            {/*
                              * T3.6 — confidence badge to the right of
                              * the action row. Renders nothing on legacy
                              * rows that have no signal; renders 'refused'
                              * tier (grey) when refusal_reason is set;
                              * otherwise renders the high/moderate/low
                              * tier per the score band.
                              */}
                            <ConfidenceBadge
                                confidence={confidence}
                                refusalReason={refusalReason}
                            />
                            <SearchStatsBadge stats={meta.search_stats} />
                            {meta.model && (
                                <span
                                    data-testid={`chat-message-${messageId}-meta`}
                                    className="mono chat-message-meta"
                                >
                                    <span data-testid={`chat-message-${messageId}-provider-model`}>
                                        {meta.provider ? `${meta.provider} · ` : ''}
                                        {meta.model}
                                    </span>
                                    {!isUiMessage(message) && message.created_at && (
                                        <span data-testid={`chat-message-${messageId}-timestamp`}>
                                            · {formatTimestamp(message.created_at)}
                                        </span>
                                    )}
                                    {meta.latency_ms !== undefined && (
                                        <span>· {(meta.latency_ms / 1000).toFixed(1)}s</span>
                                    )}
                                </span>
                            )}
                            {/*
                              * v4.5/W7 Tier 1 #5 — per-turn token + cost meter.
                              * v8.16/W3: prefers the authoritative server-resolved
                              * cost (meta.cost / cost_currency, any ISO currency) and
                              * skips the rate fetch when present; falls back to the
                              * client-side rate compute (TanStack Query on
                              * /api/chat/cost-rates) for legacy rows / metering-off.
                              * Renders nothing on user turns / rows with no token
                              * telemetry.
                              */}
                            <TokenCostMeter
                                provider={meta.provider}
                                model={meta.model}
                                promptTokens={meta.prompt_tokens}
                                completionTokens={meta.completion_tokens}
                                totalTokens={meta.total_tokens}
                                serverCost={meta.cost}
                                serverCostCurrency={meta.cost_currency}
                            />
                        </div>

                    </div>
                )}
            </div>
        </div>
    );
}

/**
 * v4.5/W7 — render a message timestamp in the format `HH:MM` for the
 * same day, `MMM D HH:MM` for older messages. ISO 8601 string in,
 * locale-aware string out. Defensive against malformed input — a bad
 * timestamp renders as `—` instead of throwing.
 */
export function formatTimestamp(iso: string): string {
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) {
        return '—';
    }
    const now = new Date();
    const sameDay = d.toDateString() === now.toDateString();
    const hh = d.getHours().toString().padStart(2, '0');
    const mm = d.getMinutes().toString().padStart(2, '0');
    if (sameDay) {
        return `${hh}:${mm}`;
    }
    return `${d.toLocaleDateString('en-US', { month: 'short', day: 'numeric' })} ${hh}:${mm}`;
}
