import { Markdown } from '../../lib/markdown';
import { Fragment, useEffect, useRef, useState, type ReactNode } from 'react';
import { CheckCircle2, PanelRight } from 'lucide-react';
import { ConversationDetails } from './ConversationDetails';
import { isVerifiedUpdate, synthesisStatus, visibleUpdates, verifiedTurns, type VerifiedTurn } from './verified-turn';
import './verified-conversation.css';
import { useUiTranslation } from '../../lib/ui-locale';
import { MessageBubble } from './MessageBubble';
import { AgentActivityBar } from './AgentActivityBar';
import { AgentResearchRibbon } from './AgentResearchRibbon';
import { OrderLookupAnswer } from './OrderLookupAnswer';
import { Icon } from '../../components/Icons';
import { Button } from '../../components/Button';
import { EditorialArtwork } from '../../components/editorial/EditorialArtwork';
import { useChatStore } from './chat.store';
import { Alert, AlertDescription, AlertIcon, AlertTitle } from '../../components/ui/alert';
import type { AgentRunEvent } from '../../lib/agent-run-events';
import { mapStatusToDataState, type SdkStatus } from './map-status-to-data-state';
import type { RenderableMessage } from './message-shape-adapters';
import {
    getAgentActivity,
    getAgentRunId,
    getMessageId,
    getTextContent,
} from './message-shape-adapters';
import type { AgentArtifactSelection } from './AgentTableArtifact';
import type { AgentChatState } from './agent-chat-session';
import type { MessageMetadata } from './chat.api';

const noop = (): void => undefined;

export interface MessageThreadProps {
    conversationId: number | null;
    projectKey?: string | null;
    /**
     * Messages to render. Owner (ChatView) calls `useChatStream()` and
     * threads `chat.messages` here. Both legacy AppMessage (from the
     * initial GET history fetch) and SDK UIMessage (live streaming
     * shape) are accepted via the shape adapters in MessageBubble.
     */
    messages: RenderableMessage[];
    /**
     * SDK status from `useChatStream().status`. Drives the
     * `data-state` attribute via `mapStatusToDataState()`.
     */
    sdkStatus?: SdkStatus;
    /**
     * Set when the initial GET /messages history fetch is in flight
     * (TanStack Query). Maps to `data-state="loading"` BEFORE the SDK
     * takes over the streaming lifecycle.
     */
    isLoadingHistory?: boolean;
    /**
     * Surface from `useChatStream().error` (or the initial-fetch
     * error). Drives `data-state="error"` + chat-thread-error.
     */
    error?: Error | null;
    /**
     * v4.5/W7 Tier 1 #2 — regenerate the LAST assistant turn. Wired
     * by ChatView to `chat.regenerate()`. Only the most-recent
     * assistant bubble gets this handler; older bubbles render
     * without the regenerate button (the SDK can only regenerate
     * the tail of the conversation).
     */
    onRegenerate?: () => void;
    /**
     * v4.5/W7 Tier 1 #3 — fork conversation at this assistant turn.
     * Receives the persisted message id (number — UIMessage rows
     * with string ids don't have a BE row yet).
     */
    onBranchAt?: (messageId: number) => void | Promise<void>;
    /**
     * v4.5/W7 Tier 1 #4 — edit a user turn and re-submit. Receives
     * the message index (from `messages[]`), the persisted numeric
     * message id (null for UIMessage rows not yet persisted), and the
     * new content. The caller MUST truncate the DB history using
     * the numeric id before re-submitting so the BE context window
     * re-runs from the edit point.
     */
    onEditUserMessage?: (messageIndex: number, messageId: number | null, newContent: string) => void | Promise<void>;
    showCounterfactual?: boolean;
    /**
     * Click handler for a citation chip — opens the cited KB document.
     * Wired by ChatView (admin-gated); forwarded to each MessageBubble.
     */
    onOpenSource?: (citation: import('./chat.api').MessageCitation) => void;
    onMcpAppMessage?: (content: string, appId: string) => Promise<void>;
    onAgentArtifactSelection?: (selection: AgentArtifactSelection) => Promise<void>;
    agentEvents?: AgentRunEvent[];
    activeAgentRunId?: string | null;
    sessionRuns?: AgentChatState['sessionRuns'];
    concurrentSession?: boolean;
    awaitingAgentConfirmation?: boolean;
    onCancelAgent?: (runId?: string) => void;
    onContinueAgent?: (runId?: string) => void;
}

/**
 * Scrollable message thread. Auto-scrolls to the bottom whenever new
 * messages arrive OR while a stream is in flight (the assistant
 * bubble grows token-by-token so the user always sees the latest).
 *
 * R11: `data-state ∈ {idle, loading, ready, empty, error}` +
 * `aria-live="polite"` so screen readers announce new messages, and
 * `aria-busy` flips during streaming.
 *
 * v4.0/W3.2: dropped the local `useQuery(['messages'])`. ChatView
 * owns the SDK hook and threads messages + status here. The internal
 * `resolveState` helper is replaced by `mapStatusToDataState()` so
 * the SDK's full status set (`submitted` | `streaming` | `ready` |
 * `error`) maps to the existing `data-state` vocabulary.
 */
export function MessageThread({
    conversationId,
    projectKey,
    messages,
    sdkStatus,
    isLoadingHistory = false,
    error = null,
    onRegenerate,
    onBranchAt,
    onEditUserMessage,
    showCounterfactual = true,
    onOpenSource,
    onMcpAppMessage,
    onAgentArtifactSelection,
    agentEvents = [],
    activeAgentRunId = null,
    sessionRuns = [],
    concurrentSession = false,
    awaitingAgentConfirmation = false,
    onCancelAgent,
    onContinueAgent,
}: MessageThreadProps): ReactNode {
    const { t, locale } = useUiTranslation();
    const italian = locale === 'it';
    const turns = verifiedTurns(messages);
    const latestAssistant = [...messages].reverse().find((message) => message.role === 'assistant' && getAgentRunId(message));
    const latestRunId = activeAgentRunId && (sdkStatus === 'submitted' || sdkStatus === 'streaming')
        ? activeAgentRunId : latestAssistant ? getAgentRunId(latestAssistant) : null;
    const latestTurn = latestRunId ? turns.get(latestRunId) : undefined;
    const [detailsChoice, setDetailsChoice] = useState<{ conversationId: number | null; runId: string; latestRunId: string | null; open: boolean } | null>(null);
    const [wide, setWide] = useState(() => typeof window !== 'undefined' && window.innerWidth >= 1100);
    useEffect(() => {
        const media = window.matchMedia?.('(min-width: 1100px)');
        if (!media) return;
        const update = () => setWide(media.matches);
        update();
        media.addEventListener('change', update);
        return () => media.removeEventListener('change', update);
    }, []);
    const choice = detailsChoice?.conversationId === conversationId && detailsChoice.latestRunId === latestRunId ? detailsChoice : null;
    const selectedTurn = choice?.open ? turns.get(choice.runId) ?? latestTurn : latestTurn;
    const autoDetails = wide && Boolean(selectedTurn?.objects.size) && !(choice?.runId === selectedTurn?.runId && !choice?.open);
    const showDetails = Boolean(selectedTurn && (choice?.open || autoDetails));
    const detailsLabel = italian ? 'Dettagli' : 'Details';
    const openDetails = (turn: VerifiedTurn) => setDetailsChoice({ conversationId, runId: turn.runId, latestRunId, open: true });
    const closeDetails = () => { if (selectedTurn) setDetailsChoice({ conversationId, runId: selectedTurn.runId, latestRunId, open: false }); };
    const threadRef = useRef<HTMLDivElement>(null);
    const [observed, setObserved] = useState<{ conversationId: number | null; runs: Set<string> }>(
        () => ({ conversationId, runs: new Set() }),
    );
    useEffect(() => {
        setObserved((previous) => {
            const sameConversation = previous.conversationId === conversationId;
            const runs = sameConversation ? new Set(previous.runs) : new Set<string>();
            for (const event of agentEvents) {
                if (event.conversation_id == null || event.conversation_id === conversationId) runs.add(event.run_id);
            }
            return sameConversation && runs.size === previous.runs.size ? previous : { conversationId, runs };
        });
    }, [agentEvents, conversationId]);

    // Stream-aware auto-scroll trigger. During token-by-token streaming
    // the assistant message accretes text inside the SAME message
    // object — `messages.length` and `sdkStatus` both stay constant
    // (`'streaming'` throughout). Without a length-aware tracker the
    // scroll wouldn't follow the growing bubble. We delegate text
    // extraction to the `getTextContent` adapter (which handles both
    // AppMessage and UIMessage shapes correctly) and sum the lengths.
    //
    // Computed inline (no useMemo) on purpose: the SDK's internal
    // state-update strategy isn't part of its public contract, so a
    // memo keyed on the `messages` reference could go stale if the
    // SDK ever mutates in place. The reduce is O(messageCount ×
    // parts) which is trivial for typical chat threads (≤100
    // messages, ≤1ms per render); the useEffect below depends on
    // the resulting scalar so it always detects growth correctly.
    const totalTextLength = messages.reduce(
        (acc, m) => acc + getTextContent(m).length,
        0,
    );

    const isStreaming = sdkStatus === 'submitted' || sdkStatus === 'streaming';
    const followBottom = useRef(true);
    const previousMessageCount = useRef(messages.length);
    const previousConversation = useRef(conversationId);

    useEffect(() => {
        if (previousConversation.current !== conversationId) followBottom.current = true;
        previousConversation.current = conversationId;
        if (messages.length > previousMessageCount.current && messages.at(-1)?.role === 'user') followBottom.current = true;
        previousMessageCount.current = messages.length;
        if (!followBottom.current) return;
        // Scroll behavior matches the user's expectation in each
        // phase: during streaming, the assistant body grows
        // token-by-token and EVERY delta would queue a fresh smooth
        // scroll → continuous interrupted animation on fast streams
        // (the browser cancels each smooth scroll mid-flight when
        // the next one starts). Use `'auto'` (instant) during the
        // streaming window so the bottom-pinning is steady, then
        // fall back to `'smooth'` for the final settle on
        // status='ready' / new turn arrival.
        threadRef.current?.scrollTo({
            top: threadRef.current.scrollHeight,
            behavior: isStreaming || window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth',
        });
    }, [
        conversationId,
        messages.length,
        sdkStatus,
        totalTextLength,
        isStreaming,
    ]);

    const state = mapStatusToDataState({
        conversationId,
        isLoading: isLoadingHistory,
        isError: error !== null,
        messageCount: messages.length,
        sdkStatus,
    });

    return (
        <div className="chat-verified-layout">
          <div className="chat-verified-main">
            {latestTurn && (latestTurn.sources.size > 0 || latestTurn.objects.size > 0) && <div className="chat-verified-tools">
                <Button variant="quiet" size="sm" leadingIcon={<PanelRight size={16} aria-hidden />} aria-expanded={showDetails}
                    onClick={() => showDetails ? closeDetails() : openDetails(latestTurn)}>{detailsLabel}</Button>
            </div>}
        <section
            ref={threadRef}
            onScroll={(event) => {
                const node = event.currentTarget;
                followBottom.current = node.scrollHeight - node.scrollTop - node.clientHeight < 80;
            }}
            data-testid="chat-thread"
            data-state={state}
            aria-label={t('Conversation messages')}
            aria-live="polite"
            aria-busy={isLoadingHistory || (isStreaming && !concurrentSession)}
            className="chat-thread-scroll"
        >
            <div className="chat-thread-content">
                {state === 'empty' && <EmptyThread />}
                {state === 'error' && (
                    <Alert
                        variant="destructive"
                        className="chat-thread-alert"
                        data-testid="chat-thread-error"
                    >
                        <AlertIcon>
                            <Icon.Alert size={16} />
                        </AlertIcon>
                        <AlertTitle>We couldn’t complete that request</AlertTitle>
                        <AlertDescription>
                            {error?.message ?? 'Could not load messages.'}
                        </AlertDescription>
                    </Alert>
                )}
                {/*
                  * Render the thread only when a conversation is
                  * active. With `conversationId === null` the thread
                  * shows the empty card (handled above by
                  * `state === 'empty'`); we'd otherwise force-cast
                  * conversationId to `number` for MessageBubble's
                  * required prop, hiding a runtime hazard if the SDK
                  * ever populates `messages` before activeId lands.
                  *
                  * The `streaming` prop is set on the LAST assistant
                  * bubble when the SDK is mid-stream — this drives
                  * the typing caret + hides the action row /
                  * citations on the in-flight turn. Without this
                  * wiring (lost when the legacy `isSending`
                  * placeholder was removed), the caret never appears
                  * during token-by-token render.
                  */}
                {conversationId !== null && (() => {
                    // v4.5/W7 — only the LAST assistant turn gets the
                    // regenerate handler (the SDK can only regenerate
                    // the tail of the conversation).
                    let lastAssistantIdx = -1;
                    for (let i = messages.length - 1; i >= 0; i--) {
                        if (messages[i].role === 'assistant') {
                            lastAssistantIdx = i;
                            break;
                        }
                    }
                    const eventsByRun = new Map<string, Map<number, AgentRunEvent>>();
                    const liveRuns = new Set(observed.conversationId === conversationId ? observed.runs : []);
                    const finalRuns = new Set<string>();
                    const questionsByRun = new Map<string, RenderableMessage>();
                    const record = (event: AgentRunEvent) => {
                        if (event.conversation_id != null && event.conversation_id !== conversationId) return;
                        const events = eventsByRun.get(event.run_id) ?? new Map<number, AgentRunEvent>();
                        events.set(event.sequence, event);
                        eventsByRun.set(event.run_id, events);
                    };
                    for (const message of messages) {
                        const runId = getAgentRunId(message);
                        if (!runId) continue;
                        if (message.role === 'user') questionsByRun.set(runId, message);
                        if (message.role === 'assistant' && !(message.metadata as MessageMetadata | null | undefined)?.session_interim) finalRuns.add(runId);
                        getAgentActivity(message).filter((event) => event.run_id === runId).forEach(record);
                    }
                    for (const event of agentEvents) {
                        if (event.conversation_id != null && event.conversation_id !== conversationId) continue;
                        liveRuns.add(event.run_id);
                        if (finalRuns.has(event.run_id) && Object.hasOwn(event.data, 'order_lookup')
                            && [...(eventsByRun.get(event.run_id)?.values() ?? [])].some((saved) =>
                                Object.hasOwn(saved.data, 'order_lookup') && saved.sequence >= event.sequence)) continue;
                        record(event);
                    }
                    const orphanRibbons = new Set<string>();
                    const renderedUpdates = new Set<string>();

                    return messages.map((m, i) => {
                        const isLast = i === messages.length - 1;
                        const streaming = isStreaming && !concurrentSession && isLast && m.role === 'assistant';
                        const mid = getMessageId(m);
                        const numericId = typeof mid === 'number' ? mid : null;
                        const metadata = m.metadata as MessageMetadata | null | undefined;
                        const turn = getAgentRunId(m) ? turns.get(getAgentRunId(m)!) : undefined;
                        const grouped = m.role === 'assistant' && turn && metadata?.session_interim;
                        if (grouped && (turn.final || renderedUpdates.has(turn.runId))) return null;
                        if (grouped) renderedUpdates.add(turn.runId);
                        const replyTo = metadata?.reply_to_user_message_id;
                        const preceding = messages[i - 1];
                        const currentRun = getAgentRunId(m);
                        const sameTurn = currentRun !== null && preceding && getAgentRunId(preceding) === currentRun;
                        const originalQuestion = replyTo && replyTo !== getMessageId(preceding ?? m) && !sameTurn
                            ? messages.find((message) => getMessageId(message) === replyTo) : undefined;
                        // Regenerate: only the LAST assistant turn,
                        // and only when NOT mid-stream (re-clicking
                        // mid-stream would race with the in-flight
                        // request).
                        const regenerateHandler =
                            i === lastAssistantIdx && !metadata?.session_interim && !isStreaming && sessionRuns.length === 0 && onRegenerate
                                ? onRegenerate
                                : undefined;
                        // Branch: any assistant message persisted
                        // (numericId set) when not mid-stream.
                        const branchHandler =
                            m.role === 'assistant' && numericId !== null && !metadata?.session_interim && !isStreaming && sessionRuns.length === 0 && onBranchAt
                                ? () => onBranchAt(numericId)
                                : undefined;
                        // Edit: any user message when not mid-stream
                         // and we have an edit callback.
                        const editHandler =
                            m.role === 'user' && !isStreaming && sessionRuns.length === 0 && onEditUserMessage
                                ? (newText: string) => onEditUserMessage(i, numericId, newText)
                                : undefined;
                        const persistedActivity = m.role === 'assistant' ? getAgentActivity(m) : [];
                        const messageRunId = getAgentRunId(m);
                        const sessionRun = sessionRuns.find((run) => run.run_id === messageRunId);
                        const isCurrentRun = messageRunId !== null && (concurrentSession ? sessionRun !== undefined : messageRunId === activeAgentRunId);
                        const runPaused = isCurrentRun && (concurrentSession ? Boolean(sessionRun?.confirmation) : awaitingAgentConfirmation);
                        const runActive = isCurrentRun && (concurrentSession ? !sessionRun?.confirmation : isStreaming);
                        const events = [...(messageRunId ? eventsByRun.get(messageRunId)?.values() ?? [] : [])]
                            .sort((a, b) => a.sequence - b.sequence);
                        const hasFinalAnswer = messageRunId !== null && finalRuns.has(messageRunId);
                        const activity = events.length > 0 ? events : persistedActivity;
                        const showLive = messageRunId !== null && (isCurrentRun || (liveRuns.has(messageRunId) && events.length > 0));
                        const renderBeforeAnswer = showLive && messageRunId !== null && m.role === 'assistant'
                            && !questionsByRun.has(messageRunId) && !orphanRibbons.has(messageRunId);
                        if (renderBeforeAnswer) orphanRibbons.add(messageRunId);
                        const showUnderQuestion = m.role === 'user' && showLive;
                        const orders = <OrderLookupAnswer events={events} finalAnswer={hasFinalAnswer}
                            active={runActive} paused={runPaused} onOpenSource={onOpenSource} />;
                        const renderRibbon = (information?: ReactNode) => (
                            <AgentResearchRibbon key={messageRunId} events={events} active={runActive} paused={runPaused}
                                answered={hasFinalAnswer} information={information} onOpenSource={onOpenSource}
                                onCancel={onCancelAgent && (() => onCancelAgent(sessionRun?.run_id))}
                                onContinue={onContinueAgent && (() => onContinueAgent(sessionRun?.run_id))} />
                        );
                        const withHistory = (render: (information: ReactNode) => ReactNode) => (
                            <AgentActivityBar events={activity} active={!hasFinalAnswer && runActive}
                                awaitingConfirmation={!hasFinalAnswer && runPaused} answered={hasFinalAnswer || m.role === 'assistant'}
                                onCancel={noop} onContinue={noop} instanceId={`message-${String(mid)}`}
                                onOpenSource={onOpenSource} footerOnly additionalDetails={turn?.updates.length ? <details className="chat-verified-activity">
                                    <summary>{italian ? 'Risultati intermedi della ricerca' : 'Intermediate research findings'} · {turn.updates.length}</summary>
                                    {renderUpdates(true)}
                                </details> : undefined}>
                                {render}
                            </AgentActivityBar>
                        );

                        // A snapshot replaces prior text. It never becomes a second persisted assistant turn.
                        const latest = events.at(-1);
                        const snapshot = runActive && !hasFinalAnswer && latest?.type === 'synthesis.snapshot'
                            && typeof latest.data.text === 'string' ? latest.data.text : '';
                        const streamBody = snapshot && <div className="chat-verified-turn" data-testid="synthesis-stream">
                            <header><strong role="status">{italian ? 'Sto scrivendo la risposta…' : 'Writing the answer…'}</strong></header>
                            <Markdown source={snapshot} project={projectKey ?? undefined} variant="answer" />
                        </div>;
                        const renderUpdates = (expanded: boolean) => turn && turn.updates.length > 0 && (
                            <div className="chat-verified-turn" data-testid={`verified-turn-${turn.runId}`}>
                                {!expanded && <header><strong>{italian ? 'Risposta in preparazione' : 'Answer in progress'}</strong>
                                    <span role="status"><CheckCircle2 size={15} aria-hidden />{runActive
                                        ? synthesisStatus(events.at(-1)?.type, italian)
                                        : (italian ? 'Informazioni verificate' : 'Verified information')}</span></header>}
                                {(expanded ? turn.updates : visibleUpdates(turn.updates)).map((update) => <MessageBubble key={getMessageId(update)} conversationId={conversationId}
                                    projectKey={projectKey} message={update} groupedInterim={isVerifiedUpdate(update)} researchComplete={expanded}
                                    researchActive={runActive} turnSources={turn.sources} onOpenSource={onOpenSource} />)}
                            </div>
                        );
                        const renderMessage = (activityInfo: ReactNode = null) => (
                            <MessageBubble
                                conversationId={conversationId}
                                message={m}
                                projectKey={projectKey}
                                streaming={streaming}
                                researchComplete={hasFinalAnswer}
                                researchActive={runActive && !hasFinalAnswer}
                                activityInfo={activityInfo}
                                orderLookup={m.role === 'assistant' && !metadata?.session_interim && !turn?.objects.size ? orders : undefined}
                                turnSources={turn?.sources}
                                onShowDetails={m.role === 'assistant' && turn && (turn.sources.size > 0 || turn.objects.size > 0) ? () => openDetails(turn) : undefined}
                                onRegenerate={regenerateHandler}
                                onBranch={branchHandler}
                                onEditSubmit={editHandler}
                                showCounterfactual={showCounterfactual}
                                onOpenSource={onOpenSource}
                                onMcpAppMessage={onMcpAppMessage}
                                onAgentArtifactSelection={onAgentArtifactSelection}
                            />
                        );

                        return (
                            <Fragment key={getMessageId(m)}>
                                {renderBeforeAnswer && renderRibbon()}
                                {originalQuestion && m.role === 'assistant' && (
                                    <p className="chat-reply-context">{getTextContent(originalQuestion)}</p>
                                )}
                                {m.role === 'assistant' && !metadata?.session_interim && turn && turn.updates.length > 0 && activity.length === 0 && (
                                    <details className="chat-verified-activity" data-testid={`verified-activity-${turn.runId}`}>
                                        <summary>{italian ? 'Risultati intermedi della ricerca' : 'Intermediate research findings'} · {turn.updates.length}</summary>
                                        {renderUpdates(true)}
                                    </details>
                                )}
                                {grouped ? (streamBody || renderUpdates(false)) : m.role === 'assistant' && !metadata?.session_interim && activity.length > 0
                                    ? withHistory(renderMessage) : renderMessage()}
                                {m.role === 'user' && !hasFinalAnswer && orders}
                                {showUnderQuestion && withHistory((information) => renderRibbon(hasFinalAnswer ? undefined : information))}
                                {m.role === 'user' && !turn?.updates.length && streamBody}
                                {m.role === 'user' && !showUnderQuestion && !hasFinalAnswer && activity.length > 0
                                    && withHistory((information) => <div className="agent-research-history-only">{information}</div>)}
                            </Fragment>
                        );
                    });
                })()}
            </div>
        </section>
          </div>
          {showDetails && selectedTurn && conversationId !== null && <ConversationDetails key={`${conversationId}:${selectedTurn.runId}`} turn={selectedTurn} conversationId={conversationId}
              mobile={!wide} onClose={closeDetails} onOpenSource={onOpenSource} />}
        </div>
    );
}

function EmptyThread(): ReactNode {
    const setDraft = useChatStore((state) => state.setDraft);
    const prompts = [
        'How does PTO work for new hires?',
        'Show me the remote work policy',
        'What’s the incident response checklist?',
    ];
    return (
        <div data-testid="chat-thread-empty" className="chat-empty-state">
            <EditorialArtwork artwork="dialogue" imgClassName="chat-empty-art" resolution="small" />
            <h2>What would you like to explore?</h2>
            <p>Ask your knowledge base. Follow the sources. Keep the conversation going.</p>
            <div className="chat-empty-prompts">
                {prompts.map((prompt, index) => (
                    <Button
                        key={prompt}
                        variant="quiet"
                        size="md"
                        data-testid={`chat-suggested-prompt-${index}`}
                        trailingIcon={<Icon.Chevron size={14} />}
                        onClick={() => setDraft(prompt)}
                    >
                        {prompt}
                    </Button>
                ))}
            </div>
        </div>
    );
}
