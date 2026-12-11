import { useEffect, useId, useRef, useState, type CSSProperties, type ReactNode } from 'react';
import * as Popover from '@radix-ui/react-popover';
import { Button } from '../../components/Button';
import { Icon } from '../../components/Icons';
import type { AgentRunEvent } from '../../lib/agent-run-events';
import { useUiTranslation } from '../../lib/ui-locale';
import {
    activityStage, researchActivityEntries, ResearchFindingDetails, stageIcon, toolNameFor, type ResearchActivityEntry,
} from './AgentActivityBar';
import type { MessageCitation } from './chat.api';

const MAX_VISIBLE_EVENTS = 5;
const CHIP_MIN_WIDTH = 119;
const COMPACT_CHIP_MIN_WIDTH = 100;
const CHIP_GAP = 7;

interface RibbonProps {
    events: AgentRunEvent[];
    active: boolean;
    paused: boolean;
    answered: boolean;
    information?: ReactNode;
    onOpenSource?: (citation: MessageCitation) => void;
    onCancel?: () => void;
    onContinue?: () => void;
}

export function AgentResearchRibbon({
    events, active, paused, answered, information, onOpenSource, onCancel, onContinue,
}: RibbonProps): ReactNode {
    const { locale: uiLocale } = useUiTranslation();
    const latest = events.at(-1);
    const locale = latest ? (latest.locale.toLowerCase().startsWith('it') ? 'it' : 'en') : uiLocale;
    const italian = locale === 'it';
    const title = italian ? 'Attività di ricerca' : 'Research activity';
    const previousLabel = italian ? 'Eventi di ricerca precedenti' : 'Earlier research events';
    const nextLabel = italian ? 'Eventi di ricerca successivi' : 'Later research events';
    const cancelLabel = italian ? 'Annulla ricerca' : 'Cancel research';
    const state = paused ? 'confirmation'
        : latest?.type === 'run.failed' || latest?.type === 'run.cancelled' ? 'failed'
            : answered || latest?.type === 'run.completed' || latest?.type === 'run.partial' ? 'settled'
                : active ? 'active' : 'disconnected';
    const [expanded, setExpanded] = useState(!answered);
    useEffect(() => { if (answered) setExpanded(false); }, [answered]);
    const rows = researchActivityEntries(events, locale);
    const lane = useRef<HTMLDivElement>(null);
    const [capacity, setCapacity] = useState(MAX_VISIBLE_EVENTS);
    // Keep an absolute endpoint when browsing history, even while new events arrive.
    const [viewEnd, setViewEnd] = useState<number | null>(null);
    const end = Math.min(viewEnd ?? rows.length, rows.length);
    const start = Math.max(0, end - capacity);
    const visible = rows.slice(start, end);
    const status = researchStatus(rows.at(-1), events, state, locale);
    const started = events.filter((event) => event.type === 'tool.started').length;
    const running = Math.min(started, pendingCalls(events).length);
    const progress = italian ? `${started - running} su ${started} concluse · ${running} in corso`
        : `${started - running} of ${started} finished · ${running} in progress`;
    const showStatus = !answered;
    const canCancel = state === 'active' && latest?.can_cancel !== false && onCancel;

    useEffect(() => {
        if (!lane.current || typeof ResizeObserver === 'undefined') return;
        const observer = new ResizeObserver(([entry]) => {
            const width = entry.contentRect.width;
            if (width > 0) {
                const chipWidth = width < CHIP_MIN_WIDTH * 3 ? COMPACT_CHIP_MIN_WIDTH : CHIP_MIN_WIDTH;
                setCapacity(Math.max(1, Math.min(MAX_VISIBLE_EVENTS,
                    Math.floor((width + CHIP_GAP) / (chipWidth + CHIP_GAP)))));
            }
        });
        observer.observe(lane.current);
        return () => observer.disconnect();
    }, []);

    return (
        <section className="agent-research-ribbon" data-testid="agent-activity-bar" aria-label={title} data-state={state}>
            <button type="button" className="agent-research-label" aria-expanded={expanded}
                onClick={() => setExpanded(!expanded)}>
                {italian ? 'Avanzamento e fonti · non è la risposta finale' : 'Progress and sources · not the final answer'}
            </button>
            <div hidden={!expanded}>
            <div className="agent-research-strip">
                <span className="agent-research-label"><Icon.Activity size={15} aria-hidden="true" />
                    <span>{italian ? 'Ricerca' : 'Research'}</span>
                </span>
                <Button variant="quiet" size="sm" iconOnly className="agent-research-previous" aria-label={previousLabel} title={previousLabel}
                    disabled={start === 0} onClick={() => setViewEnd(end - 1)}>
                    <Icon.Chevron size={14} />
                </Button>
                <div ref={lane} className="agent-research-window" role="group" aria-label={title}
                    style={{ '--research-visible-slots': capacity } as CSSProperties}>
                    {visible.map((row, index) => (
                        <div className="agent-research-slot" key={row.event.sequence}
                            data-arriving={viewEnd === null && index === visible.length - 1 && state === 'active' ? '' : undefined}
                            style={{ '--research-travel-slots': capacity - index } as CSSProperties}>
                            <ResearchEventChip entry={row} locale={locale} onOpenSource={onOpenSource} />
                        </div>
                    ))}
                </div>
                <Button variant="quiet" size="sm" iconOnly aria-label={nextLabel} title={nextLabel}
                    disabled={end >= rows.length} onClick={() => setViewEnd(end + 1 >= rows.length ? null : end + 1)}>
                    <Icon.Chevron size={14} />
                </Button>
                {information && <span className="agent-research-info">{information}</span>}
            </div>
            </div>
            {showStatus && (
                <div className="agent-research-progress">
                    <div className="agent-research-status" role="status" title={status}>
                        <span className="agent-research-pulse" aria-hidden="true" />
                        <span className="agent-research-status-text" key={status}>{status}</span>
                    </div>
                    {state === 'active' && started > 0 && <span className="agent-research-count" aria-live="polite">{progress}</span>}
                    {canCancel && (
                        <Button variant="quiet" size="sm" iconOnly aria-label={cancelLabel} title={cancelLabel}
                            data-testid="agent-activity-cancel" onClick={onCancel}>
                            <Icon.Close size={14} />
                        </Button>
                    )}
                    {paused && onContinue && (
                        <Button variant="primary" size="sm" data-testid="agent-activity-continue" onClick={onContinue}>
                            {italian ? 'Continua la ricerca' : 'Continue search'}
                        </Button>
                    )}
                </div>
            )}
        </section>
    );
}

function ResearchEventChip({ entry, locale, onOpenSource }: {
    entry: ResearchActivityEntry;
    locale: 'it' | 'en';
    onOpenSource?: (citation: MessageCitation) => void;
}): ReactNode {
    const [open, setOpen] = useState(false);
    const pinned = useRef(false);
    const returnFocus = useRef(false);
    const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
    const trigger = useRef<HTMLButtonElement>(null);
    const id = useId();
    const icon = entry.findings.length > 0 || entry.event.data.result_kind === 'documents'
        ? <Icon.File size={14} /> : stageIcon(entry.kind, 14);
    const clearTimer = () => {
        if (timer.current !== null) clearTimeout(timer.current);
    };
    useEffect(() => () => {
        if (timer.current !== null) clearTimeout(timer.current);
    }, []);

    const close = () => {
        clearTimer();
        pinned.current = false;
        setOpen(false);
    };
    const closeAfterHover = () => {
        clearTimer();
        if (!pinned.current) timer.current = setTimeout(close, 160);
    };

    return (
        <Popover.Root open={open} onOpenChange={(value) => { if (!value) close(); }}>
            <Popover.Anchor asChild>
                <Button ref={trigger} size="sm" variant="secondary" className="agent-research-chip"
                    leadingIcon={icon} data-kind={entry.kind} title={entry.label}
                    aria-haspopup="dialog" aria-controls={open ? id : undefined} aria-expanded={open}
                    onPointerEnter={(event) => {
                        if (event.pointerType !== 'mouse') return;
                        clearTimer();
                        timer.current = setTimeout(() => setOpen(true), 120);
                    }}
                    onPointerLeave={closeAfterHover}
                    onClick={() => {
                        clearTimer();
                        if (pinned.current) close();
                        else {
                            pinned.current = true;
                            returnFocus.current = true;
                            setOpen(true);
                        }
                    }}>
                    {entry.label}
                </Button>
            </Popover.Anchor>
            <Popover.Portal>
                <Popover.Content className="agent-research-popover" id={id} aria-label={entry.title}
                    side="top" align="start" sideOffset={7} collisionPadding={12} hideWhenDetached
                    onPointerEnter={clearTimer} onPointerLeave={closeAfterHover}
                    onInteractOutside={(event) => {
                        if (event.target instanceof Node && trigger.current?.contains(event.target)) event.preventDefault();
                        else returnFocus.current = false;
                    }}
                    onOpenAutoFocus={(event) => { if (!pinned.current) event.preventDefault(); }}
                    onCloseAutoFocus={(event) => {
                        event.preventDefault();
                        if (returnFocus.current) trigger.current?.focus({ preventScroll: true });
                        returnFocus.current = false;
                    }}>
                    <strong>{entry.title}</strong>
                    {entry.detail && <p>{entry.detail}</p>}
                    <ResearchFindingDetails findings={entry.findings} locale={locale} onOpenSource={onOpenSource && ((citation) => {
                        returnFocus.current = false;
                        close();
                        onOpenSource(citation);
                    })} />
                </Popover.Content>
            </Popover.Portal>
        </Popover.Root>
    );
}

function pendingCalls(events: AgentRunEvent[]): AgentRunEvent[] {
    let calls: AgentRunEvent[] = [];
    for (const event of events) {
        if (event.type === 'tool.started') {
            calls.push(event);
        } else if (['research.source_received', 'tool.completed', 'tool.failed'].includes(event.type)) {
            const index = calls.findIndex((call) => {
                if (call.data.execution_id != null && event.data.execution_id != null) {
                    return call.data.execution_id === event.data.execution_id;
                }
                return call.data.action_id != null && call.data.action_id === event.data.action_id
                    && call.data.research_flow_id === event.data.research_flow_id && call.data.wave_id === event.data.wave_id;
            });
            if (index >= 0) calls.splice(index, 1);
        } else if (event.type === 'wave.completed') {
            calls = calls.filter((call) => call.data.wave_id !== event.data.id);
        } else if (event.type === 'synthesis.started') {
            calls = [];
        }
    }

    return calls;
}

function researchStatus(
    entry: ResearchActivityEntry | undefined,
    events: AgentRunEvent[],
    state: 'active' | 'settled' | 'confirmation' | 'failed' | 'disconnected',
    locale: 'it' | 'en',
): string {
    if (state !== 'active') return activityStage(events.at(-1), state, locale).title;
    if ([...events].reverse().find(event => ['synthesis.started', 'research.started', 'research.queued', 'tool.started', 'wave.started'].includes(event.type))?.type === 'synthesis.started') {
        return locale === 'it' ? 'Sto organizzando le idee…' : 'I’m organizing the findings…';
    }
    const calls = pendingCalls(events);
    const names = [...new Set(calls.map((call) => {
        const name = typeof call.data.mcp_server_name === 'string' ? call.data.mcp_server_name : toolNameFor(call);
        return call.data.tool_kind === 'knowledge' ? (locale === 'it' ? 'documenti' : 'documents') : name;
    }).filter(Boolean))];
    const finding = entry?.findings.at(-1)?.text;
    if (calls.length > 1) {
        const list = new Intl.ListFormat(locale, { style: 'short', type: 'conjunction' }).format(names);
        const parallel = locale === 'it' ? `${calls.length} ricerche in parallelo` : `${calls.length} searches in parallel`;
        return [parallel, list, finding].filter(Boolean).join(' · ');
    }
    const last = finding ?? (entry ? [entry.title, entry.detail].filter(Boolean).join(' · ') : null);
    if (last && calls.length === 1 && names[0] && (finding || entry?.event.type === 'research.source_received'
        || entry?.event.type === 'tool.completed' || entry?.event.type === 'tool.failed')) {
        return `${last} · ${locale === 'it' ? 'In corso' : 'In progress'}: ${names[0]}`;
    }

    if (last) return last;
    return activityStage(events.at(-1), state, locale).title;
}
