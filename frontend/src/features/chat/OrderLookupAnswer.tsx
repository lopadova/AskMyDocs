import { FileText } from 'lucide-react';
import { Button } from '../../components/Button';
import type { AgentRunEvent } from '../../lib/agent-run-events';
import type { MessageCitation } from './chat.api';

interface OrderLookup {
    verified: number;
    knowledge: 'pending' | 'searched' | 'partial' | 'failed';
    orders: Array<{
        id: string;
        outcome: 'verified' | 'unverified' | 'failed' | 'timeout';
        current: { status: string; source: string; observed_at: string | null; execution_id: number } | null;
        emails: Array<{ date: string; quote: string; citation: MessageCitation }>;
        different_statuses: boolean;
    }>;
}

const terminal = ['run.completed', 'run.partial', 'run.cancelled', 'run.failed'];

export function OrderLookupAnswer({ events, finalAnswer = false, active, paused, onOpenSource }: {
    events: AgentRunEvent[];
    finalAnswer?: boolean;
    active: boolean;
    paused: boolean;
    onOpenSource?: (source: MessageCitation) => void;
}) {
    const newest = [...events].reverse();
    const snapshot = newest.find((event) => Object.hasOwn(event.data, 'order_lookup'));
    const lookup = snapshot?.data.order_lookup as OrderLookup | null | undefined;
    if (!lookup || !Array.isArray(lookup.orders)) return null;

    const italian = snapshot?.locale.startsWith('it');
    const end = newest.find((event) => terminal.includes(event.type))?.type;
    const finished = finalAnswer || Boolean(end);
    const interrupted = end === 'run.cancelled' || end === 'run.failed';
    const progress = italian
        ? `${lookup.verified} di ${lookup.orders.length} verificati`
        : `${lookup.verified} of ${lookup.orders.length} verified`;
    const phase = interrupted ? (italian ? 'ricerca interrotta' : 'search interrupted')
        : finished ? (finalAnswer ? null : italian ? 'ricerca terminata' : 'search finished')
            : paused ? (italian ? 'in attesa di conferma' : 'awaiting confirmation')
                : active ? (italian ? 'ricerca in corso' : 'search in progress')
                    : (italian ? 'in attesa di aggiornamenti' : 'waiting for updates');
    const copy = italian ? {
        heading: 'Stato degli ordini', current: 'Stato attuale', email: 'Email del',
        difference: 'Le fonti riportano stati diversi.',
        failed: 'Consultazione API fallita', timeout: 'Tempo scaduto', unverified: 'Stato attuale da verificare',
        emailUnavailable: 'Ricerca email incompleta',
    } : {
        heading: 'Order status', current: 'Current status', email: 'Email dated',
        difference: 'The sources report different statuses.',
        failed: 'API lookup failed', timeout: 'Lookup timed out', unverified: 'Current status unverified',
        emailUnavailable: 'Email search incomplete',
    };
    const displayed = lookup.orders.filter((order) => finished || order.current || order.emails.length > 0
        || order.outcome === 'failed' || order.outcome === 'timeout');
    const dateTime = new Intl.DateTimeFormat(italian ? 'it' : 'en', { dateStyle: 'medium', timeStyle: 'short' });
    const dateLabel = (iso: string) => <time dateTime={iso}>{dateTime.format(new Date(iso))}</time>;

    return (
        <section className="agent-order-lookup" aria-label={copy.heading} data-testid="agent-order-lookup">
            <p className="agent-progressive-status" role="status">{phase ? `${progress} · ${phase}` : progress}</p>
            {displayed.length > 0 && <ul>
                {displayed.map((order) => <li key={order.id}>
                    <h3>{order.id}</h3>
                    {order.current ? <div>
                        <p>{copy.current} <strong>{order.current.status}</strong></p>
                        <p className="agent-order-attribution">
                            <cite>{order.current.source}</cite>
                            {order.current.observed_at && <> · {dateLabel(order.current.observed_at)}</>}
                        </p>
                    </div> : <p>{order.outcome === 'failed' ? copy.failed : order.outcome === 'timeout' ? copy.timeout : copy.unverified}</p>}
                    {order.emails.map((email) => <figure key={email.citation.document_id}>
                        <blockquote>{email.quote}</blockquote>
                        <figcaption className="agent-order-attribution">
                            {copy.email} {dateLabel(email.date)}
                            {onOpenSource
                                ? <Button variant="secondary" size="sm" leadingIcon={<FileText size={14} />}
                                    onClick={() => onOpenSource(email.citation)}>{email.citation.title}</Button>
                                : <cite>{email.citation.title}</cite>}
                        </figcaption>
                    </figure>)}
                    {order.different_statuses && <p className="agent-order-attribution">{copy.difference}</p>}
                </li>)}
            </ul>}
            {finished && lookup.knowledge !== 'searched' && <p>{copy.emailUnavailable}</p>}
        </section>
    );
}
