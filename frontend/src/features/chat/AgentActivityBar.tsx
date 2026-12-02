import { useUiTranslation } from "../../lib/ui-locale";
import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import type { AgentRunEvent } from '../../lib/agent-run-events';
import { Icon } from '../../components/Icons';
import { Button } from '../../components/Button';
import { Badge } from '../../components/ui/badge';
import { researchTasks, researchTaskCopy } from '../agent/research-tasks';
import { progressiveCopy, progressiveFindings } from '../agent/progressive-findings';
import type { MessageCitation } from './chat.api';
import './agent-research-timeline.css';
import { AgentResearchTasks } from './AgentResearchTasks';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogTrigger } from '../../components/ui/dialog';

export interface AgentActivityBarProps {
    events: AgentRunEvent[];
    active: boolean;
    awaitingConfirmation: boolean;
    onCancel: () => void;
    onContinue: () => void;
    instanceId?: string;
    embedded?: boolean;
    footerOnly?: boolean;
    /** Render the answer with the compact activity action in its footer. */
    children?: (activityInfo: ReactNode) => ReactNode;
}

type ActivityState = 'active' | 'settled' | 'confirmation' | 'failed' | 'disconnected';
type ActivityStageKind = 'starting' | 'documents' | 'planning' | 'api' | 'mcp' | 'analyzing' | 'ready' | 'confirmation' | 'error';

interface ActivityStage {
    kind: ActivityStageKind;
    title: string;
    detail: string;
}

const RING_RADIUS = 18;
const RING_CIRCUMFERENCE = 2 * Math.PI * RING_RADIUS;

export function AgentActivityBar({
    events,
    active,
    awaitingConfirmation,
    onCancel,
    onContinue,
    instanceId,
    embedded = false,
    footerOnly = false,
    children,
}: AgentActivityBarProps): ReactNode {
    const { t: translateInterface } = useUiTranslation();
    const [expanded, setExpanded] = useState(false);
    const [modalOpen, setModalOpen] = useState(false);
    const [collapsedRunId, setCollapsedRunId] = useState<string | null>(null);
    const barRef = useRef<HTMLDivElement>(null);
    const infoRef = useRef<HTMLButtonElement>(null);
    const restoreInfoFocus = useRef(false);
    const generatedId = useId();
    const timelineId = `agent-activity-timeline-${instanceId ?? generatedId}`;
    const latest = events[events.length - 1];
    const locale = latest?.locale?.toLowerCase().startsWith('it') ? 'it' : 'en';
    const tasks = researchTasks(events);
    const taskCopy = researchTaskCopy(locale);
    const eventTask = (event: AgentRunEvent | undefined) => event?.run_id === latest?.run_id
        ? tasks.find((task) => task.id === event?.data.research_flow_id)
        : undefined;
    const copy = locale === 'it'
        ? {
            fallback: 'L’assistente sta lavorando.',
            info: 'Informazioni sulla risposta',
            close: 'Chiudi informazioni',
            details: 'Cronologia attività',
            showDetails: 'Mostra attività',
            hideDetails: 'Nascondi attività',
            cancel: 'Annulla',
            proceed: 'Continua la ricerca',
            calls: 'chiamate',
            seconds: 's rimanenti',
            events: 'eventi',
            mcpDetails: 'Dettagli chiamata MCP',
            kbDetails: 'Dettagli ricerca',
            query: 'Query',
            parameters: 'Parametri',
            response: 'Risposta',
            error: 'Errore',
            server: 'Server',
            runtime: 'Runtime',
            copy: 'Copia',
            copied: 'Copiato',
            copyFailed: 'Copia non riuscita',
        }
        : {
            fallback: 'The assistant is working.',
            info: 'Answer information',
            close: 'Close information',
            details: 'Activity timeline',
            showDetails: 'Show activity',
            hideDetails: 'Hide activity',
            cancel: 'Cancel',
            proceed: 'Continue search',
            calls: 'calls',
            seconds: 's remaining',
            events: 'events',
            mcpDetails: 'MCP call details',
            kbDetails: 'Search details',
            query: 'Query',
            parameters: 'Parameters',
            response: 'Response',
            error: 'Error',
            server: 'Server',
            runtime: 'Runtime',
            copy: 'Copy',
            copied: 'Copied',
            copyFailed: 'Copy failed',
        };
    // Child counters belong to one branch, not to the entire multi-question turn.
    const progress = tasks.length > 1 && latest?.data.research_flow_id != null ? null : latest?.progress;
    const physical = progress?.physical;
    const logical = progress?.logical;
    const metric = physical && physical.estimated.likely > 0 ? physical : logical;
    const completed = metric?.completed ?? 0;
    const likely = Math.max(completed, metric?.estimated.likely ?? 0);
    const terminalFailure = latest?.type === 'run.failed' || latest?.type === 'run.cancelled';
    const state: ActivityState = awaitingConfirmation
        ? 'confirmation'
        : active
            ? 'active'
            : terminalFailure
                ? 'failed'
                : latest?.type === 'run.completed' || latest?.type === 'run.partial' || children !== undefined
                    ? 'settled'
                    : 'disconnected';
    const percent = activityPercent(latest, likely, completed, state);
    const stage = activityStage(latest, state, locale);
    const timelineEvents = events.filter((event) => (
        (typeof event.message === 'string' && event.message !== '')
        || mcpDebugData(event) !== null
        || kbDebugData(event) !== null
        // Per-question document searches carry a status, not a translated message.
        || (event.type === 'research.task' && eventTask(event) !== undefined
            && typeof event.data.task_status === 'string' && Object.hasOwn(taskCopy.labels, event.data.task_status))
    ));
    const progressOffset = RING_CIRCUMFERENCE * (1 - percent / 100);

    // Keep the ready state visible for 200 ms. Only retire the bar once its
    // answer exists, so details never disappear during the history handoff.
    const canCollapse = state === 'settled' && children !== undefined && events.length > 0;
    const runId = latest?.run_id ?? timelineId;
    const compact = canCollapse && (footerOnly || collapsedRunId === runId);
    const isModalOpen = modalOpen || (compact && expanded);
    useEffect(() => {
        setCollapsedRunId(null);
        if (!canCollapse || footerOnly) return;
        const timer = window.setTimeout(() => {
            restoreInfoFocus.current = barRef.current?.contains(document.activeElement) ?? false;
            setCollapsedRunId(runId);
        }, 200);
        return () => window.clearTimeout(timer);
    }, [canCollapse, footerOnly, runId]);

    useEffect(() => {
        if (compact && restoreInfoFocus.current) {
            if (!isModalOpen) infoRef.current?.focus({ preventScroll: true });
            restoreInfoFocus.current = false;
        }
    }, [compact, isModalOpen]);

    if (events.length === 0 && !active && !awaitingConfirmation) return children?.(null) ?? null;

    const renderQuestionBadge = (event: AgentRunEvent | undefined) => {
        if (!event || tasks.length < 2 || event.run_id !== latest?.run_id) return null;
        const task = eventTask(event);
        // Events without a branch belong to the shared turn. An unknown branch
        // must not be presented as either a known question or a global search.
        const shared = event.data.research_flow_id == null && event.data.research_run_id == null;
        const label = task ? taskCopy.question(task.id) : shared ? taskCopy.allQuestions : taskCopy.unknownQuestion;

        return (
            <Badge
                variant="outline"
                className="agent-research-badge"
                data-scope={task ? 'question' : shared ? 'shared' : 'unknown'}
                data-question-id={task?.id}
                title={task ? `${label}: ${task.question}` : label}
            >
                {label}
                {task && <span className="sr-only">: {task.question}</span>}
            </Badge>
        );
    };
    const currentQuestionBadge = renderQuestionBadge(latest);

    const renderTimeline = () => (
        <section className="agent-activity-details" id={timelineId} data-testid="agent-activity-timeline">
            <div className="agent-activity-details-header">
                <strong>{copy.details}</strong>
                <span>{timelineEvents.length} {copy.events}</span>
            </div>
            <ol>
                {timelineEvents.map((event) => {
                    const debug = mcpDebugData(event);
                    const kbDebug = kbDebugData(event);
                    const eventState = event.type === 'run.failed' || event.type === 'run.cancelled'
                        ? 'failed'
                        : event.type === 'run.awaiting_confirmation'
                            ? 'confirmation'
                            : event.type === 'run.completed' || event.type === 'run.partial'
                                ? 'settled'
                                : 'active';
                    const eventStage = activityStage(event, eventState, locale);
                    const message = event.message || (event.type === 'research.task' ? eventTask(event)?.question : null);

                    return (
                        <li
                            key={event.sequence}
                            className={debug || kbDebug ? 'agent-activity-event has-mcp-debug' : 'agent-activity-event'}
                            data-kind={eventStage.kind}
                        >
                            <span className="agent-activity-event-icon" aria-hidden="true">{stageIcon(eventStage.kind, 12)}</span>
                            <div className="agent-activity-event-content">
                                <div className="agent-activity-event-heading">
                                    <strong>{eventStage.title}</strong>
                                    {renderQuestionBadge(event)}
                                    {event.created_at && <time dateTime={event.created_at}>{eventTime(event.created_at, locale)}</time>}
                                </div>
                                {message && <span className="agent-activity-event-message">{message}</span>}
                                {debug && (
                                    <details className="agent-mcp-debug" data-testid={`agent-mcp-debug-${event.sequence}`}>
                                        <summary>
                                            <span className="agent-mcp-debug-title">{copy.mcpDetails}</span>
                                            <span className="agent-mcp-debug-tool">{debug.tool_remote_name}</span>
                                            <span className="agent-mcp-debug-status" data-status={debug.status}>
                                                {debug.status} · {debug.duration_ms} ms
                                            </span>
                                        </summary>
                                        <div className="agent-mcp-debug-body">
                                            <dl className="agent-mcp-debug-meta">
                                                <div>
                                                    <dt>{copy.server}</dt>
                                                    <dd>{debug.server_name ?? debug.connection_id ?? '—'}</dd>
                                                </div>
                                                <div>
                                                    <dt>{copy.runtime}</dt>
                                                    <dd>{debug.runtime}</dd>
                                                </div>
                                                <div>
                                                    <dt>Method</dt>
                                                    <dd>{debug.method}</dd>
                                                </div>
                                                <div>
                                                    <dt>{translateInterface("Tool")}</dt>
                                                    <dd>{debug.tool_local_name}</dd>
                                                </div>
                                            </dl>
                                            <DebugJson
                                                label={copy.parameters}
                                                value={debug.parameters}
                                                variant="parameters"
                                                locale={locale}
                                                copyLabel={copy.copy}
                                                copiedLabel={copy.copied}
                                                copyFailedLabel={copy.copyFailed}
                                            />
                                            <DebugJson
                                                label={copy.response}
                                                value={debug.response}
                                                variant="response"
                                                locale={locale}
                                                copyLabel={copy.copy}
                                                copiedLabel={copy.copied}
                                                copyFailedLabel={copy.copyFailed}
                                            />
                                            {debug.error != null && (
                                                <DebugJson
                                                    label={copy.error}
                                                    value={debug.error}
                                                    variant="error"
                                                    locale={locale}
                                                    copyLabel={copy.copy}
                                                    copiedLabel={copy.copied}
                                                    copyFailedLabel={copy.copyFailed}
                                                />
                                            )}
                                        </div>
                                    </details>
                                )}
                                {kbDebug && (
                                    <details className="agent-mcp-debug" data-testid={`agent-kb-debug-${event.sequence}`}>
                                        <summary>
                                            <span className="agent-mcp-debug-title">{copy.kbDetails}</span>
                                            <span className="agent-mcp-debug-tool">{kbDebug.tool_display_name}</span>
                                            <span className="agent-mcp-debug-status" data-status={kbDebug.status}>
                                                {kbDebug.status} · {kbDebug.duration_ms} ms
                                            </span>
                                        </summary>
                                        <div className="agent-mcp-debug-body">
                                            <dl className="agent-mcp-debug-meta">
                                                <div>
                                                    <dt>{copy.query}</dt>
                                                    <dd>{kbDebug.query ?? (locale === 'it' ? 'tutti i documenti' : 'all documents')}</dd>
                                                </div>
                                            </dl>
                                            <DebugJson
                                                label={copy.response}
                                                value={kbDebug.response}
                                                variant="response"
                                                locale={locale}
                                                copyLabel={copy.copy}
                                                copiedLabel={copy.copied}
                                                copyFailedLabel={copy.copyFailed}
                                            />
                                            {kbDebug.error != null && (
                                                <DebugJson
                                                    label={copy.error}
                                                    value={kbDebug.error}
                                                    variant="error"
                                                    locale={locale}
                                                    copyLabel={copy.copy}
                                                    copiedLabel={copy.copied}
                                                    copyFailedLabel={copy.copyFailed}
                                                />
                                            )}
                                        </div>
                                    </details>
                                )}
                            </div>
                        </li>
                    );
                })}
            </ol>
        </section>
    );
    const information = compact ? (
        <DialogTrigger asChild>
            <Button
                ref={infoRef}
                variant="quiet"
                size="sm"
                iconOnly
                className="agent-activity-info"
                data-testid="agent-activity-info"
                aria-label={copy.info}
                title={copy.info}
            >
                <Icon.Info size={15} />
            </Button>
        </DialogTrigger>
    ) : null;

    const bar = (
        <aside
            data-testid="agent-activity-bar"
            data-state={state}
            aria-live="polite"
            aria-busy={active}
            className={embedded ? 'agent-activity-card is-embedded' : 'agent-activity-card'}
        >
            <AgentResearchTasks tasks={tasks} locale={locale} />
            <div className="agent-activity-main">
                <div
                    className="agent-activity-ring"
                    data-active={active || undefined}
                    data-kind={stage.kind}
                    role="progressbar"
                    aria-valuemin={0}
                    aria-valuemax={100}
                    aria-valuenow={percent}
                    aria-label={`${stage.title}: ${percent}%`}
                >
                    <svg viewBox="0 0 44 44" aria-hidden="true">
                        <circle className="agent-activity-ring-track" cx="22" cy="22" r={RING_RADIUS} />
                        <circle
                            data-testid="agent-activity-progress"
                            className="agent-activity-ring-value"
                            cx="22"
                            cy="22"
                            r={RING_RADIUS}
                            strokeDasharray={RING_CIRCUMFERENCE}
                            strokeDashoffset={progressOffset}
                        />
                    </svg>
                    <span className="agent-activity-stage-icon" data-live={active || undefined} aria-hidden="true">
                        {stageIcon(stage.kind)}
                    </span>
                </div>
                <div className="agent-activity-content">
                    <div className="agent-activity-heading-row">
                        <strong data-testid="agent-activity-heading" className="agent-activity-heading">
                            {active && <span className="agent-activity-live" aria-hidden="true" />}
                            {stage.title}
                        </strong>
                        <div className="agent-activity-metrics">
                            {likely > 0 && <span data-testid="agent-activity-calls">{completed} / ~{likely} {copy.calls}</span>}
                            {progress?.eta_ms != null && <span>{Math.ceil(progress.eta_ms / 1000)} {copy.seconds}</span>}
                        </div>
                    </div>
                    <div data-testid="agent-activity-message" className={`agent-activity-message${currentQuestionBadge ? ' has-question' : ''}`}>
                        {currentQuestionBadge}
                        <span className="agent-activity-message-text">
                            {stage.detail || latest?.message || (active && eventTask(latest)?.question) || copy.fallback}
                        </span>
                    </div>
                </div>
                {timelineEvents.length > 0 && (
                    <Button
                        variant="quiet"
                        size="sm"
                        className="agent-activity-details-toggle"
                        leadingIcon={<Icon.Eye size={13} />}
                        aria-expanded={expanded}
                        aria-controls={timelineId}
                        aria-label={expanded ? copy.hideDetails : copy.showDetails}
                        onClick={() => setExpanded((value) => !value)}
                    >
                        <span>{expanded ? copy.hideDetails : copy.details}</span>
                        <span className="agent-activity-count">{timelineEvents.length}</span>
                    </Button>
                )}
                {active && (
                    <Button
                        variant="secondary"
                        size="sm"
                        className="agent-activity-cancel"
                        leadingIcon={<Icon.Close size={12} />}
                        aria-label={copy.cancel}
                        data-testid="agent-activity-cancel"
                        onClick={onCancel}
                    >
                        <span>{copy.cancel}</span>
                    </Button>
                )}
                {awaitingConfirmation && (
                    <Button variant="primary" size="sm" data-testid="agent-activity-continue" onClick={onContinue}>
                        {copy.proceed}
                    </Button>
                )}
            </div>
            {expanded && !compact && timelineEvents.length > 0 && renderTimeline()}
        </aside>
    );

    return (
        <Dialog
            open={isModalOpen}
            onOpenChange={(open) => {
                setModalOpen(open);
                if (!open) setExpanded(false);
            }}
        >
            {!footerOnly && (children ? (
                <div
                    ref={barRef}
                    className="agent-activity-collapse"
                    data-compact={compact}
                    aria-hidden={compact || undefined}
                    inert={compact || undefined}
                >
                    <div className="agent-activity-collapse-inner">{bar}</div>
                </div>
            ) : bar)}
            {children?.(information)}
            <DialogContent
                className="agent-activity-modal"
                data-testid="agent-activity-modal"
                showCloseButton={false}
            >
                <DialogHeader>
                    <div className="agent-activity-modal-heading">
                        <DialogTitle>{copy.info}</DialogTitle>
                        <DialogClose asChild>
                            <Button variant="quiet" size="sm" iconOnly aria-label={copy.close} title={copy.close}>
                                <Icon.Close size={15} />
                            </Button>
                        </DialogClose>
                    </div>
                    <DialogDescription className="agent-activity-modal-summary">
                        <strong>{stage.title}</strong>
                        <span>{stage.detail || latest?.message || copy.fallback}</span>
                        {likely > 0 && <span>{completed} / ~{likely} {copy.calls}</span>}
                        {progress?.eta_ms != null && <span>{Math.ceil(progress.eta_ms / 1000)} {copy.seconds}</span>}
                    </DialogDescription>
                </DialogHeader>
                {isModalOpen && (
                    <div className="agent-activity-modal-body">
                        <AgentResearchTasks tasks={tasks} locale={locale} />
                        {renderTimeline()}
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}

const inlineEventTypes = new Set([
    'retrieval.started', 'retrieval.completed', 'retrieval.failed',
    'research.planned', 'research.task', 'research.source_received', 'research.findings',
    'tool.started', 'tool.completed', 'tool.failed', 'synthesis.started',
]);

export function hasInlineResearch(events: AgentRunEvent[]): boolean {
    return events.some((event) => inlineEventTypes.has(event.type));
}

export function AgentResearchTimeline({ events, active, paused, answered, onOpenSource, onCancel, onContinue }: {
    events: AgentRunEvent[];
    active: boolean;
    paused: boolean;
    answered: boolean;
    onOpenSource?: (citation: MessageCitation) => void;
    onCancel?: () => void;
    onContinue?: () => void;
}): ReactNode {
    const latest = events.at(-1);
    const italian = latest?.locale.toLowerCase().startsWith('it') ?? false;
    const locale = italian ? 'it' : 'en';
    const title = italian ? 'Attività di ricerca' : 'Research activity';
    const terminal = latest?.type;
    const state: ActivityState = paused ? 'confirmation'
        : terminal === 'run.failed' || terminal === 'run.cancelled' ? 'failed'
            : terminal === 'run.completed' || terminal === 'run.partial' ? 'settled'
                : active ? 'active' : answered ? 'settled' : 'disconnected';
    const status = state === 'active' ? (italian ? 'In corso' : 'In progress')
        : state === 'settled' && terminal === 'run.partial' ? (italian ? 'Risultato parziale' : 'Partial result')
            : state === 'settled' ? (italian ? 'Completata' : 'Completed') : activityStage(latest, state, locale).title;
    const tasks = researchTasks(events);
    const findingCopy = progressiveCopy(locale, 'researching');
    const findings = new Map(progressiveFindings(events).map((finding) => [finding.id, finding]));
    const announced = new Set<string>();
    const earlyExecutions = new Set(events.filter((event) => event.type === 'research.source_received')
        .map((event) => event.data.execution_id));
    const rows = events.filter((event) => inlineEventTypes.has(event.type)
        && !(event.type === 'tool.completed' && event.data.execution_id != null && earlyExecutions.has(event.data.execution_id)));
    const currentSequence = state === 'active' ? rows.at(-1)?.sequence : undefined;

    return (
        <section className="agent-research-timeline" data-testid="agent-activity-bar" aria-label={title} data-state={state}>
            <span className="agent-research-timeline-avatar" aria-hidden="true"><Icon.Activity size={19} /></span>
            <div className="agent-research-timeline-body">
                <header className="agent-research-timeline-header">
                    <strong>{title}</strong>
                    <span className="agent-research-timeline-status" role="status">{status}</span>
                </header>
                <div role="log" aria-label={title} aria-relevant="additions">
                    <ol className="agent-research-timeline-events">
                        {rows.map((event) => {
                            const eventFindings = progressiveFindings([event]).flatMap(({ id }) => {
                                const finding = findings.get(id);
                                if (!finding || announced.has(id)) return [];
                                announced.add(id);
                                return [finding];
                            });
                            if (event.type === 'research.findings' && eventFindings.length === 0) return null;
                            const task = tasks.find(({ id }) => id === event.data.research_flow_id);
                            const stage = researchTimelineStage(event, locale);
                            const detail = event.type === 'tool.started'
                                ? [stage.detail, stringValue(event.data.purpose) ?? task?.question].filter(Boolean).join(' · ')
                                : event.type === 'research.task' ? task?.question : stage.detail;
                            const result = ['research.source_received', 'research.findings', 'tool.completed', 'retrieval.completed'].includes(event.type);
                            return (
                                <li key={event.sequence} className="agent-research-timeline-event" data-result={result || undefined}
                                    data-current={(event.sequence === currentSequence && event.type === 'synthesis.started') || undefined}>
                                    <span className="agent-research-timeline-icon" aria-hidden="true">{stageIcon(stage.kind, 15)}</span>
                                    <div className="agent-research-timeline-entry">
                                        <div className="agent-research-timeline-entry-heading">
                                            <strong>{stage.title}</strong>
                                            {event.created_at && <time dateTime={event.created_at}>{eventTime(event.created_at, locale)}</time>}
                                        </div>
                                        {event.type === 'research.planned' && tasks.length > 1
                                            ? <AgentResearchTasks tasks={tasks} locale={locale} />
                                            : detail && event.type !== 'research.findings' && <p>{detail}</p>}
                                        {eventFindings.map((finding) => (
                                            <div className="agent-research-timeline-finding" key={finding.id}>
                                                <p>{finding.text}</p>
                                                {onOpenSource ? <Button variant="secondary" size="sm" leadingIcon={<Icon.File size={14} />}
                                                    aria-label={`${findingCopy.source}: ${finding.citation.title}`}
                                                    onClick={() => onOpenSource(finding.citation)}>{finding.citation.title}</Button>
                                                    : <span>{finding.citation.title}</span>}
                                                <details><summary>{findingCopy.quote}</summary><blockquote>{finding.quote}</blockquote></details>
                                            </div>
                                        ))}
                                    </div>
                                </li>
                            );
                        })}
                    </ol>
                </div>
                {(active || paused) && <div className="agent-research-timeline-actions">
                    {active && latest?.can_cancel !== false && onCancel && (
                        <Button variant="secondary" size="sm" data-testid="agent-activity-cancel" onClick={onCancel}>
                            {italian ? 'Annulla' : 'Cancel'}
                        </Button>
                    )}
                    {paused && onContinue && (
                        <Button variant="primary" size="sm" data-testid="agent-activity-continue" onClick={onContinue}>
                            {italian ? 'Continua la ricerca' : 'Continue search'}
                        </Button>
                    )}
                </div>}
            </div>
        </section>
    );
}

function researchTimelineStage(event: AgentRunEvent, locale: 'it' | 'en'): ActivityStage {
    const italian = locale === 'it';
    const stage = activityStage(event, 'active', locale);
    const name = [stringValue(event.data.mcp_server_name), toolNameFor(event)].filter(Boolean).join(' · ');
    if (event.type === 'research.findings') return { ...stage, kind: 'ready' };
    if (event.type === 'tool.started') {
        return { ...stage, detail: name || event.message || '' };
    }
    if (event.type === 'tool.completed' || event.type === 'research.source_received') {
        const count = event.data.result_count;
        const documents = event.data.result_kind === 'documents';
        const title = typeof count === 'number' && Number.isSafeInteger(count) && count >= 0
            ? italian
                ? (documents ? (count === 1 ? 'Trovato 1 documento' : `Trovati ${count} documenti`) : (count === 1 ? 'Ricevuto 1 risultato' : `Ricevuti ${count} risultati`))
                : (documents ? (count === 1 ? 'Found 1 document' : `Found ${count} documents`) : (count === 1 ? 'Received 1 result' : `Received ${count} results`))
            : (italian ? 'Fonte consultata' : 'Source consulted');
        return { kind: 'ready', title, detail: name || event.message || '' };
    }
    if (event.type === 'retrieval.failed') return { kind: 'error', title: italian ? 'Ricerca non riuscita' : 'Search failed', detail: event.message ?? '' };
    return stage;
}

function activityPercent(
    event: AgentRunEvent | undefined,
    likely: number,
    completed: number,
    state: ActivityState,
): number {
    if (state === 'settled' || state === 'failed') return 100;
    if (state === 'confirmation') return 72;
    if (likely > 0) return Math.max(8, Math.min(94, Math.round((completed / likely) * 100)));

    const phase = event?.type.split('.')[0];
    if (phase === 'retrieval') return 18;
    if (phase === 'plan') return 34;
    if (phase === 'tool') return event?.type === 'tool.completed' ? 68 : 52;
    if (phase === 'synthesis') return 86;

    return 8;
}

function activityStage(
    event: AgentRunEvent | undefined,
    state: ActivityState,
    locale: 'it' | 'en',
): ActivityStage {
    const italian = locale === 'it';
    if (state === 'disconnected') {
        return {
            kind: 'error',
            title: italian ? 'Aggiornamenti interrotti' : 'Activity updates interrupted',
            detail: italian
                ? 'Lo stato della ricerca non è confermato: non è ancora disponibile una risposta finale.'
                : 'The search status is unconfirmed: a final answer is not yet available.',
        };
    }
    if (state === 'confirmation') {
        return {
            kind: 'confirmation',
            title: italian ? 'Serve una conferma' : 'Confirmation needed',
            detail: event?.message ?? '',
        };
    }
    if (state === 'failed') {
        return {
            kind: 'error',
            title: event?.type === 'run.cancelled'
                ? (italian ? 'Attività annullata' : 'Activity cancelled')
                : (italian ? 'Qualcosa non ha funzionato' : 'Something went wrong'),
            detail: event?.message ?? '',
        };
    }
    if (event?.type === 'run.completed' || event?.type === 'run.partial' || state === 'settled') {
        return {
            kind: 'ready',
            title: italian ? 'Risultato pronto' : 'Result ready',
            detail: event?.message ?? '',
        };
    }
    if (event?.type === 'research.findings') {
        return { kind: 'documents', title: locale === 'it' ? 'Risultati verificati' : 'Verified findings',
            detail: locale === 'it' ? 'La ricerca continua sulle altre fonti.' : 'Research continues across the remaining sources.' };
    }
    if (event?.type === 'research.queued' || event?.type === 'research.started' || event?.message_key === 'run.assessing') {
        const title = event.type === 'research.queued' ? (italian ? 'Ricerca in coda' : 'Search queued')
            : event.type === 'research.started' ? (italian ? 'Ricerca in corso' : 'Searching')
                : (italian ? 'Verifico il contesto' : 'Checking context');
        return { kind: 'planning', title, detail: event.message ?? '' };
    }
    if (event?.type.startsWith('research.')) {
        const copy = researchTaskCopy(locale);
        const status = event.data.task_status;
        return {
            kind: status === 'documents' ? 'documents' : ['failed', 'partial', 'cancelled'].includes(String(status)) ? 'error' : 'planning',
            title: event.type === 'research.planned' ? copy.title
                : typeof status === 'string' && status in copy.labels ? copy.labels[status as keyof typeof copy.labels]
                    : italian ? 'Ricerche indipendenti' : 'Independent research',
            detail: event.type === 'research.planned' ? copy.subtitle : event.message ?? '',
        };
    }

    const toolKind = toolKindFor(event);
    const toolName = toolNameFor(event);
    const serverName = stringValue(event?.data.mcp_server_name) ?? mcpDebugDataForEvent(event)?.server_name;
    const mcpDetail = [serverName, toolName].filter(Boolean).join(' · ');

    if (event?.type === 'tool.started' || event?.type === 'tool.progress') {
        if (toolKind === 'mcp') {
            return {
                kind: 'mcp',
                title: italian ? 'Chiamata MCP' : 'Calling MCP',
                detail: mcpDetail,
            };
        }
        if (toolKind === 'knowledge' || toolKind === 'catalog') {
            return {
                kind: 'documents',
                title: toolKind === 'catalog'
                    ? (italian ? 'Ricerca nel catalogo documenti' : 'Searching the document catalog')
                    : (italian ? 'Ricerca nei documenti' : 'Searching documents'),
                detail: kbQueryDetail(event, italian),
            };
        }

        return {
            kind: 'api',
            title: italian ? 'Chiamata API' : 'Calling API',
            detail: toolName,
        };
    }
    if (event?.type === 'tool.completed') {
        return {
            kind: 'analyzing',
            title: italian ? 'Analisi del risultato' : 'Analyzing result',
            detail: toolKind === 'mcp'
                ? mcpDetail
                : (toolKind === 'knowledge' || toolKind === 'catalog') ? kbQueryDetail(event, italian) : toolName,
        };
    }
    if (event?.type === 'tool.failed') {
        return {
            kind: 'error',
            title: italian ? 'Chiamata non riuscita' : 'Call failed',
            detail: toolKind === 'mcp'
                ? mcpDetail
                : (toolKind === 'knowledge' || toolKind === 'catalog') ? kbQueryDetail(event, italian) : toolName,
        };
    }
    if (event?.type.startsWith('retrieval.')) {
        return event.type === 'retrieval.started'
            ? {
                  kind: 'documents',
                  title: italian ? 'Ricerca nei documenti' : 'Searching documents',
                  detail: italian ? 'Knowledge base' : 'Knowledge base',
              }
            : {
                  kind: 'analyzing',
                  title: italian ? 'Analisi delle fonti' : 'Analyzing sources',
                  detail: event.message ?? '',
              };
    }
    if (event?.type.startsWith('plan.')) {
        return {
            kind: 'planning',
            title: italian ? 'Pianificazione' : 'Planning',
            detail: event.message ?? '',
        };
    }
    if (event?.type.startsWith('synthesis.')) {
        return {
            kind: 'analyzing',
            title: italian ? 'Preparazione della risposta' : 'Preparing the answer',
            detail: event.message ?? '',
        };
    }

    return {
        kind: 'starting',
        title: italian ? 'Avvio della ricerca' : 'Starting search',
        detail: event?.message ?? '',
    };
}

function stageIcon(kind: ActivityStageKind, size = 16): ReactNode {
    if (kind === 'documents') return <Icon.Search size={size} />;
    if (kind === 'planning' || kind === 'analyzing') return <Icon.Brain size={size} />;
    if (kind === 'api') return <Icon.Api size={size} />;
    if (kind === 'mcp') return <Icon.Mcp size={size} />;
    if (kind === 'ready') return <Icon.Check size={size} />;
    if (kind === 'confirmation') return <Icon.Bolt size={size} />;
    if (kind === 'error') return <Icon.Alert size={size} />;

    return <Icon.Activity size={size} />;
}

function toolKindFor(event: AgentRunEvent | undefined): 'api' | 'mcp' | 'knowledge' | 'catalog' {
    const explicit = stringValue(event?.data.tool_kind);
    if (explicit === 'mcp' || explicit === 'knowledge' || explicit === 'catalog') return explicit;
    if (mcpDebugDataForEvent(event) !== null) return 'mcp';
    if (kbDebugDataForEvent(event) !== null) return 'knowledge';
    const name = stringValue(event?.data.tool);

    return name?.startsWith('mcp_') ? 'mcp' : 'api';
}

/** The query/catalog-filter text for a knowledge/catalog tool event, falling back to the tool's display name. */
function kbQueryDetail(event: AgentRunEvent | undefined, italian: boolean): string {
    const query = kbDebugDataForEvent(event)?.query;
    if (query) return query;

    return italian ? 'tutti i documenti' : 'all documents';
}

function toolNameFor(event: AgentRunEvent | undefined): string {
    const name = stringValue(event?.data.mcp_tool_name)
        ?? stringValue(event?.data.tool_display_name)
        ?? stringValue(event?.message_params.tool)
        ?? stringValue(event?.data.tool)
        ?? '';

    return name.replaceAll('_', ' ');
}

function mcpDebugDataForEvent(event: AgentRunEvent | undefined): McpDebugData | null {
    return event ? mcpDebugData(event) : null;
}

function kbDebugDataForEvent(event: AgentRunEvent | undefined): KbDebugData | null {
    return event ? kbDebugData(event) : null;
}

function stringValue(value: unknown): string | null {
    return typeof value === 'string' && value.trim() !== '' ? value.trim() : null;
}

function eventTime(value: string, locale: 'it' | 'en'): string {
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return '';

    return new Intl.DateTimeFormat(locale === 'it' ? 'it-IT' : 'en-US', {
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
    }).format(date);
}

interface McpDebugData {
    method: string;
    runtime: string;
    server_name: string | null;
    connection_id: string | null;
    tool_local_name: string;
    tool_remote_name: string;
    status: string;
    duration_ms: number;
    parameters: unknown;
    response: unknown;
    error: unknown;
}

function mcpDebugData(event: AgentRunEvent): McpDebugData | null {
    const candidate = event.data.mcp_debug;
    if (candidate === null || typeof candidate !== 'object' || Array.isArray(candidate)) return null;
    const debug = candidate as Record<string, unknown>;
    if (
        typeof debug.method !== 'string'
        || typeof debug.runtime !== 'string'
        || typeof debug.tool_local_name !== 'string'
        || typeof debug.tool_remote_name !== 'string'
        || typeof debug.status !== 'string'
        || typeof debug.duration_ms !== 'number'
    ) return null;

    return {
        method: debug.method,
        runtime: debug.runtime,
        server_name: typeof debug.server_name === 'string' ? debug.server_name : null,
        connection_id: typeof debug.connection_id === 'string' ? debug.connection_id : null,
        tool_local_name: debug.tool_local_name,
        tool_remote_name: debug.tool_remote_name,
        status: debug.status,
        duration_ms: debug.duration_ms,
        parameters: debug.parameters,
        response: debug.response,
        error: debug.error,
    };
}

interface KbDebugData {
    tool_name: string;
    tool_display_name: string;
    status: string;
    duration_ms: number;
    query: string | null;
    response: unknown;
    error: unknown;
}

/** Reads event.data.kb_debug — the search_knowledge_base/list_knowledge_documents counterpart of mcpDebugData(). */
function kbDebugData(event: AgentRunEvent): KbDebugData | null {
    const candidate = event.data.kb_debug;
    if (candidate === null || typeof candidate !== 'object' || Array.isArray(candidate)) return null;
    const debug = candidate as Record<string, unknown>;
    if (
        typeof debug.tool_name !== 'string'
        || typeof debug.tool_display_name !== 'string'
        || typeof debug.status !== 'string'
        || typeof debug.duration_ms !== 'number'
    ) return null;

    return {
        tool_name: debug.tool_name,
        tool_display_name: debug.tool_display_name,
        status: debug.status,
        duration_ms: debug.duration_ms,
        query: typeof debug.query === 'string' ? debug.query : null,
        response: debug.response,
        error: debug.error,
    };
}

function DebugJson({
    label,
    value,
    variant,
    locale,
    copyLabel,
    copiedLabel,
    copyFailedLabel,
}: {
    label: string;
    value: unknown;
    variant: 'parameters' | 'response' | 'error';
    locale: 'it' | 'en';
    copyLabel: string;
    copiedLabel: string;
    copyFailedLabel: string;
}): ReactNode {
    const [copyState, setCopyState] = useState<'idle' | 'copied' | 'failed'>('idle');
    const formatted = prettyJson(value);
    const normalized = normalizeDebugValue(value);
    const inspectorCopy = locale === 'it'
        ? { fields: 'campi', items: 'elementi', empty: 'Vuoto', raw: 'JSON grezzo', more: 'altri valori' }
        : { fields: 'fields', items: 'items', empty: 'Empty', raw: 'Raw JSON', more: 'more values' };

    async function copyJson(): Promise<void> {
        if (!navigator.clipboard?.writeText) {
            setCopyState('failed');
            return;
        }
        try {
            await navigator.clipboard.writeText(formatted);
            setCopyState('copied');
            window.setTimeout(() => setCopyState('idle'), 1600);
        } catch {
            setCopyState('failed');
        }
    }

    const buttonLabel = copyState === 'copied'
        ? copiedLabel
        : copyState === 'failed'
            ? copyFailedLabel
            : copyLabel;

    return (
        <section className="agent-mcp-debug-json" data-variant={variant}>
            <div className="agent-mcp-debug-json-heading">
                <div className="agent-mcp-debug-json-title">
                    <span className="agent-mcp-debug-json-icon" aria-hidden="true">
                        {variant === 'parameters'
                            ? <Icon.Api size={12} />
                            : variant === 'response'
                                ? <Icon.Activity size={12} />
                                : <Icon.Alert size={12} />}
                    </span>
                    <h4>{label}</h4>
                    <span className="agent-mcp-debug-json-summary">{debugValueSummary(normalized, inspectorCopy)}</span>
                </div>
                <Button
                    variant="quiet"
                    size="sm"
                    className="agent-mcp-debug-copy"
                    aria-label={`${buttonLabel}: ${label}`}
                    onClick={() => void copyJson()}
                    data-state={copyState}
                    leadingIcon={copyState === 'copied' ? <Icon.Check size={11} /> : <Icon.Copy size={11} />}
                >
                    {buttonLabel}
                </Button>
            </div>
            <div className="agent-mcp-debug-inspector" data-testid={`agent-mcp-debug-${variant}`}>
                <DebugValueRoot value={normalized} copy={inspectorCopy} />
            </div>
            <details className="agent-mcp-debug-raw">
                <summary>{inspectorCopy.raw}</summary>
                <pre>{formatted}</pre>
            </details>
        </section>
    );
}

interface DebugInspectorCopy {
    fields: string;
    items: string;
    empty: string;
    raw: string;
    more: string;
}

const MAX_DEBUG_ENTRIES = 100;

function DebugValueRoot({ value, copy }: { value: unknown; copy: DebugInspectorCopy }): ReactNode {
    if (Array.isArray(value)) {
        return <DebugEntries entries={value.map((item, index) => [String(index), item])} depth={0} copy={copy} />;
    }
    if (isDebugRecord(value)) {
        return <DebugEntries entries={Object.entries(value)} depth={0} copy={copy} />;
    }

    return <DebugPrimitive value={value} copy={copy} />;
}

function DebugEntries({
    entries,
    depth,
    copy,
}: {
    entries: Array<[string, unknown]>;
    depth: number;
    copy: DebugInspectorCopy;
}): ReactNode {
    if (entries.length === 0) return <span className="agent-mcp-debug-empty">{copy.empty}</span>;
    const visible = entries.slice(0, MAX_DEBUG_ENTRIES);
    const remaining = entries.length - visible.length;

    return (
        <div className="agent-mcp-debug-entries">
            {visible.map(([key, entryValue]) => (
                <div className="agent-mcp-debug-entry" key={`${depth}-${key}`}>
                    <span className="agent-mcp-debug-key" title={key}>{key}</span>
                    <div className="agent-mcp-debug-value">
                        <DebugValue value={entryValue} depth={depth + 1} copy={copy} />
                    </div>
                </div>
            ))}
            {remaining > 0 && (
                <div className="agent-mcp-debug-more">+{remaining} {copy.more}</div>
            )}
        </div>
    );
}

function DebugValue({
    value,
    depth,
    copy,
}: {
    value: unknown;
    depth: number;
    copy: DebugInspectorCopy;
}): ReactNode {
    const entries = Array.isArray(value)
        ? value.map((item, index): [string, unknown] => [String(index), item])
        : isDebugRecord(value)
            ? Object.entries(value)
            : null;
    if (entries === null) return <DebugPrimitive value={value} copy={copy} />;

    const isArray = Array.isArray(value);
    return (
        <details className="agent-mcp-debug-node" open={depth < 2}>
            <summary>
                <span className="agent-mcp-debug-node-kind">{isArray ? 'Array' : 'Object'}</span>
                <span>{entries.length} {isArray ? copy.items : copy.fields}</span>
            </summary>
            <DebugEntries entries={entries} depth={depth} copy={copy} />
        </details>
    );
}

function DebugPrimitive({ value, copy }: { value: unknown; copy: DebugInspectorCopy }): ReactNode {
    if (value === null || value === undefined) {
        return <span className="agent-mcp-debug-primitive" data-type="null">null</span>;
    }
    if (typeof value === 'boolean' || typeof value === 'number') {
        return <span className="agent-mcp-debug-primitive" data-type={typeof value}>{String(value)}</span>;
    }
    if (typeof value === 'string') {
        return (
            <span className="agent-mcp-debug-primitive" data-type="string">
                {value === '' ? copy.empty : value}
            </span>
        );
    }

    return <span className="agent-mcp-debug-primitive" data-type="unknown">{String(value)}</span>;
}

function debugValueSummary(value: unknown, copy: DebugInspectorCopy): string {
    if (Array.isArray(value)) return `${value.length} ${copy.items}`;
    if (isDebugRecord(value)) return `${Object.keys(value).length} ${copy.fields}`;
    if (value === null || value === undefined || value === '') return copy.empty;

    return typeof value;
}

function normalizeDebugValue(value: unknown, depth = 0): unknown {
    if (depth >= 12) return value;
    if (typeof value === 'string') {
        const parsed = parseEmbeddedJson(value);
        return parsed === value ? value : normalizeDebugValue(parsed, depth + 1);
    }
    if (Array.isArray(value)) {
        return value.map((item) => normalizeDebugValue(item, depth + 1));
    }
    if (isDebugRecord(value)) {
        return Object.fromEntries(
            Object.entries(value).map(([key, entryValue]) => [key, normalizeDebugValue(entryValue, depth + 1)]),
        );
    }

    return value;
}

function parseEmbeddedJson(value: string): unknown {
    const trimmed = value.trim();
    if (! ((trimmed.startsWith('{') && trimmed.endsWith('}')) || (trimmed.startsWith('[') && trimmed.endsWith(']')))) {
        return value;
    }
    try {
        return JSON.parse(trimmed) as unknown;
    } catch {
        const documents = trimmed.split(/\n\s*\n(?=\s*[\[{])/);
        if (documents.length < 2) return value;
        try {
            return documents.map((document) => JSON.parse(document) as unknown);
        } catch {
            return value;
        }
    }
}

function isDebugRecord(value: unknown): value is Record<string, unknown> {
    return value !== null && typeof value === 'object' && ! Array.isArray(value);
}

function prettyJson(value: unknown): string {
    if (value === undefined) return 'null';

    try {
        return JSON.stringify(value, null, 2) ?? 'null';
    } catch {
        return String(value);
    }
}
