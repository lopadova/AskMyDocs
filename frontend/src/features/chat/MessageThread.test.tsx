import { act, fireEvent, render, screen, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { ReactElement } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { AgentRunEvent } from '../../lib/agent-run-events';
import type { Message } from './chat.api';
import { MessageThread } from './MessageThread';
import { findingEvent } from './progressive-answer.test-fixtures';

const completedEvent: AgentRunEvent = {
    run_id: 'run-1',
    sequence: 2,
    type: 'run.completed',
    phase: 'run',
    locale: 'it-IT',
    message_key: 'run.completed',
    message_params: {},
    message: 'La risposta è pronta.',
    progress: null,
    can_cancel: false,
    data: {},
    created_at: '2026-08-30T10:00:01+00:00',
};

function message(
    id: number,
    role: Message['role'],
    content: string,
    metadata: Message['metadata'] = null,
): Message {
    return {
        id,
        role,
        content,
        metadata,
        rating: null,
        created_at: '2026-08-30T10:00:00+00:00',
    };
}

function renderThread(node: ReactElement) {
    const queryClient = new QueryClient({
        defaultOptions: { queries: { retry: false } },
    });

    return render(
        <QueryClientProvider client={queryClient}>
            {node}
        </QueryClientProvider>,
    );
}

describe('MessageThread agent activity', () => {
    beforeEach(() => {
        Object.defineProperty(HTMLElement.prototype, 'scrollTo', {
            configurable: true,
            value: vi.fn(),
        });
    });

    it('shows historical findings in the answer info after reload', () => {
        const user = message(10, 'user', 'Informazioni sul reso', { agent_run_id: 'run-1', agent_activity: [findingEvent, completedEvent] });
        const assistant = message(11, 'assistant', 'Il cliente ha poi trovato il barcode.', { agent_run_id: 'run-1' });
        renderThread(<MessageThread conversationId={1} messages={[user, assistant]} sdkStatus="ready" />);
        expect(screen.queryByTestId('agent-activity-bar')).not.toBeInTheDocument();
        expect(screen.queryByText('Il cliente segnala il barcode mancante il 3 luglio.')).not.toBeInTheDocument();
        fireEvent.click(within(screen.getByTestId('chat-message-11')).getByRole('button', { name: 'Informazioni sulla risposta' }));
        expect(within(screen.getByRole('dialog')).getByText('Il cliente segnala il barcode mancante il 3 luglio.')).toBeVisible();
    });

    it('keeps only the info action for reloaded turns that ended without an answer', () => {
        const user = message(10, 'user', 'Informazioni sul reso', { agent_run_id: 'run-1', agent_activity: [findingEvent,
            { ...completedEvent, type: 'run.failed' }] });
        renderThread(<MessageThread conversationId={1} messages={[user]} sdkStatus="ready" />);
        expect(screen.queryByTestId('agent-activity-bar')).not.toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Informazioni sulla risposta' }));
        expect(within(screen.getByRole('dialog')).getByText('Il cliente segnala il barcode mancante il 3 luglio.')).toBeVisible();
    });

    it('deduplicates findings and opens the verified excerpt in a popover', () => {
        const user = message(10, 'user', 'Informazioni sul reso', { agent_run_id: 'run-1', agent_activity: [findingEvent] });
        const openSource = vi.fn();
        renderThread(<MessageThread conversationId={1} messages={[user]} sdkStatus="streaming" activeAgentRunId="run-1"
            agentEvents={[findingEvent]} onOpenSource={openSource} />);
        const ribbon = screen.getByRole('group', { name: 'Attività di ricerca' });
        const chips = within(ribbon).getAllByRole('button');
        expect(chips).toHaveLength(1);
        fireEvent.click(chips[0]);
        const details = screen.getByRole('dialog', { name: 'Risultati verificati' });
        expect(details).toHaveTextContent('Il cliente segnala il barcode mancante il 3 luglio.');
        fireEvent.click(within(details).getByText('Passaggio della fonte'));
        expect(details).toHaveTextContent('Der Barcode fehlt für die Rücksendung.');
        fireEvent.click(within(details).getByRole('button', { name: 'Apri fonte: Email del 3 luglio, 13:52' }));
        expect(openSource).toHaveBeenCalledWith(expect.objectContaining({ document_id: 11 }));
    });

    it('shows independently reviewed summaries in the expandable research panel', () => {
        const user = message(10, 'user', 'Controlla ordine', { agent_run_id: 'run-1' });
        const result = { ...completedEvent, type: 'research.result', data: {
            execution_id: 1, summaries: ['Il sistema registra l’ordine come spedito.'],
        } };
        renderThread(<MessageThread conversationId={1} messages={[user]} sdkStatus="streaming"
            activeAgentRunId="run-1" agentEvents={[result]} />);
        fireEvent.click(screen.getByRole('button', { name: 'Riassunto verificato' }));
        expect(screen.getByRole('dialog', { name: 'Evidenza preliminare verificata' }))
            .toHaveTextContent('Il sistema registra l’ordine come spedito.');
    });

    it('counts two different KB intents as parallel searches even though their source labels match', () => {
        const user = message(10, 'user', 'Cerca gli ordini 123 e 456 nelle email', { agent_run_id: 'run-1' });
        const first = { ...completedEvent, type: 'tool.started', sequence: 1, data: {
            tool_kind: 'knowledge', execution_id: 31, purpose: 'Ordine 123',
        } };
        const second = { ...first, sequence: 2, data: { ...first.data, execution_id: 32, purpose: 'Ordine 456' } };
        const client = new QueryClient();
        const renderEvents = (events: AgentRunEvent[]) => <QueryClientProvider client={client}>
            <MessageThread conversationId={1} messages={[user]} sdkStatus="streaming" activeAgentRunId="run-1" agentEvents={events} />
        </QueryClientProvider>;
        const { rerender } = render(renderEvents([first, second]));
        expect(screen.getByRole('status')).toHaveTextContent('2 ricerche in parallelo');
        rerender(renderEvents([first, second, { ...first, sequence: 3, type: 'tool.completed', data: { ...first.data, result_kind: 'documents', result_count: 1 } }]));
        expect(screen.getByRole('status')).not.toHaveTextContent('2 ricerche in parallelo');
        expect(screen.getByRole('status')).toHaveTextContent('In corso: documenti');
    });

    it('groups parallel calls and removes each one as its result arrives', () => {
        const user = message(10, 'user', 'Controlla ordini e reso', { agent_run_id: 'run-1' });
        const first = { ...completedEvent, type: 'tool.started', sequence: 1, conversation_id: 4,
            data: { tool_kind: 'api', execution_id: 31, tool_display_name: 'Gescat' } };
        const second = { ...first, sequence: 2, data: { ...first.data, execution_id: 32, tool_kind: 'knowledge' } };
        const early = { ...first, sequence: 3, type: 'research.source_received',
            data: { ...first.data, result_count: 8, result_kind: 'items' } };
        const client = new QueryClient();
        const renderEvents = (agentEvents: AgentRunEvent[]) => <QueryClientProvider client={client}><MessageThread conversationId={4}
            messages={[user]} sdkStatus="streaming" activeAgentRunId="run-1" agentEvents={agentEvents} /></QueryClientProvider>;
        const { rerender } = render(renderEvents([first, second]));
        expect(screen.getByRole('status')).toHaveTextContent('2 ricerche in parallelo · Gescat e documenti');
        rerender(renderEvents([first, second, early, { ...early, type: 'tool.completed', sequence: 4 },
            { ...early, sequence: 5, conversation_id: 5 }]));
        expect(screen.getByRole('status')).toHaveTextContent('Ricevuti 8 risultati');
        expect(screen.getByRole('status')).toHaveTextContent('In corso: documenti');
        expect(screen.getByRole('status')).not.toHaveTextContent('in parallelo');
        expect(within(screen.getByRole('group', { name: 'Attività di ricerca' })).getAllByRole('button')).toHaveLength(3);
        rerender(renderEvents([first, second, early, { ...early, type: 'synthesis.started', sequence: 5 }]));
        expect(screen.getByRole('status')).toHaveTextContent('Sto organizzando le idee…');

    });

    it('shows only five events, preserves the browsing position on new arrivals, and retains the ribbon until reload', () => {
        const user = message(10, 'user', 'Cerca le fonti', { agent_run_id: 'run-1' });
        const assistant = message(11, 'assistant', 'Risposta finale', { agent_run_id: 'run-1' });
        const results = Array.from({ length: 7 }, (_, index): AgentRunEvent => ({
            ...completedEvent, type: 'research.source_received', sequence: index + 1, conversation_id: 1,
            data: { execution_id: index + 1, tool_kind: 'api', tool_display_name: `Gescat ${index + 1}` },
        }));
        const client = new QueryClient();
        const renderEvents = (agentEvents: AgentRunEvent[], finished = false) => <QueryClientProvider client={client}>
            <MessageThread conversationId={1} messages={finished
                ? [{ ...user, metadata: { ...user.metadata, agent_activity: results } }, assistant] : [user]}
                sdkStatus={finished ? 'ready' : 'streaming'} activeAgentRunId={finished ? null : 'run-1'} agentEvents={agentEvents} />
        </QueryClientProvider>;
        const { rerender } = render(renderEvents(results.slice(0, 6)));
        const ribbon = () => within(screen.getByRole('group', { name: 'Attività di ricerca' }));
        expect(ribbon().getAllByRole('button')).toHaveLength(5);
        expect(ribbon().queryByRole('button', { name: 'API · Gescat 1' })).not.toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Eventi di ricerca precedenti' }));
        expect(ribbon().getByRole('button', { name: 'API · Gescat 1' })).toBeVisible();

        rerender(renderEvents(results));
        expect(ribbon().getByRole('button', { name: 'API · Gescat 1' })).toBeVisible();
        rerender(renderEvents([], true));
        const panel = screen.getByRole('button', { name: 'Avanzamento e fonti · non è la risposta finale' });
        expect(panel).toHaveAttribute('aria-expanded', 'false');
        fireEvent.click(panel);
        expect(ribbon().getByRole('button', { name: 'API · Gescat 1' })).toBeVisible();
        expect(screen.queryByRole('status')).not.toBeInTheDocument();
        const next = screen.getByRole('button', { name: 'Eventi di ricerca successivi' });
        fireEvent.click(next);
        fireEvent.click(next);
        expect(ribbon().getByRole('button', { name: 'API · Gescat 7' })).toBeVisible();
    });

    it.each([50, 1390])('keeps the chat fixed for new findings at scroll position %i', (scrollTop) => {
        const user = message(10, 'user', 'Informazioni sul reso', { agent_run_id: 'run-1' });
        const client = new QueryClient();
        const { container, rerender } = render(<QueryClientProvider client={client}><MessageThread conversationId={1}
            messages={[user]} sdkStatus="streaming" activeAgentRunId="run-1" agentEvents={[findingEvent]} /></QueryClientProvider>);
        const thread = container.querySelector<HTMLElement>('[data-testid="chat-thread"]')!;
        Object.defineProperties(thread, { scrollHeight: { configurable: true, value: 2000 }, clientHeight: { configurable: true, value: 600 } });
        thread.scrollTop = scrollTop;
        fireEvent.scroll(thread);
        vi.mocked(thread.scrollTo).mockClear();
        rerender(<QueryClientProvider client={client}><MessageThread conversationId={1} messages={[user]} sdkStatus="streaming"
            activeAgentRunId="run-1" agentEvents={[findingEvent, { ...findingEvent, sequence: 2 }]} /></QueryClientProvider>);
        expect(thread.scrollTo).not.toHaveBeenCalled();
    });

    it('keeps the empty chat illustration in sync with the rendered theme', async () => {
        const originalTheme = document.documentElement.getAttribute('data-theme');
        try {
            document.documentElement.dataset.theme = 'dark';
            renderThread(<MessageThread conversationId={1} messages={[]} sdkStatus="ready" />);
            const image = screen.getByTestId('chat-thread-empty').querySelector('img')!;
            expect(image).toHaveClass('chat-empty-art');
            expect(image).toHaveAttribute('src', '/editorial/dialogue-night-small.webp');
            await act(async () => { document.documentElement.dataset.theme = 'light'; });
            expect(image).toHaveAttribute('src', '/editorial/dialogue-day-small.webp');
        } finally {
            await act(async () => {
                if (originalTheme) document.documentElement.setAttribute('data-theme', originalTheme);
                else document.documentElement.removeAttribute('data-theme');
            });
        }
    });

    it('moves persisted activity into the answer footer and opens its timeline in a modal', async () => {
        const user = message(10, 'user', 'Dove si trova la spedizione?', { agent_run_id: 'run-1' });
        const assistant = message(11, 'assistant', 'La spedizione è stata consegnata.', {
            agent_run_id: 'run-1',
            agent_activity: [completedEvent],
            tool_calls: [
                { id: 'tool-orders', name: 'mcp_hubhive_orders_list', status: 'completed' },
                { id: 'tool-orders', name: 'mcp_hubhive_orders_list', status: 'completed' },
            ],
        });

        const { container } = renderThread(
            <MessageThread
                conversationId={4}
                messages={[user, assistant]}
                sdkStatus="ready"
            />,
        );

        const content = container.querySelector('.chat-thread-content');
        expect(content).not.toBeNull();
        expect(Array.from(content!.querySelectorAll('[data-role], [data-testid="agent-activity-bar"]')).map((node) => (
            node.getAttribute('data-role') ?? node.getAttribute('data-testid')
        ))).toEqual(['user', 'assistant']);
        expect(screen.queryByTestId('agent-activity-bar')).not.toBeInTheDocument();
        expect(screen.getByText('La spedizione è stata consegnata.')).toBeInTheDocument();
        expect(screen.queryByTestId('chat-message-11-tool-calls')).not.toBeInTheDocument();
        expect(screen.queryByText('mcp_hubhive_orders_list')).not.toBeInTheDocument();
        const info = await within(screen.getByTestId('chat-message-11')).findByRole('button', { name: 'Informazioni sulla risposta' });
        fireEvent.click(info);
        expect(within(screen.getByRole('dialog')).getByTestId('agent-activity-timeline')).toHaveTextContent('La risposta è pronta.');
    });

    it('shows the live activity immediately after the active user request', () => {
        const startedEvent: AgentRunEvent = {
            ...completedEvent,
            sequence: 1,
            type: 'tool.started',
            message: 'Sto chiamando shipments-get.',
            data: {
                tool: 'mcp_hubhive_shipments_get',
                tool_kind: 'mcp',
                tool_display_name: 'shipments-get',
                mcp_server_name: 'HubHive',
                mcp_tool_name: 'shipments-get',
            },
        };
        const user = message(20, 'user', 'Controlla la spedizione.', { agent_run_id: 'run-live' });

        const { container } = renderThread(
            <MessageThread
                conversationId={4}
                messages={[user]}
                sdkStatus="streaming"
                agentEvents={[{ ...startedEvent, run_id: 'run-live' }]}
                activeAgentRunId="run-live"
                onCancelAgent={vi.fn()}
            />,
        );

        const content = container.querySelector('.chat-thread-content');
        expect(Array.from(content!.children).map((node) => (
            node.getAttribute('data-role') ?? node.getAttribute('data-testid')
        ))).toEqual(['user', 'agent-activity-bar']);
        expect(screen.getByRole('status')).toHaveTextContent('Chiamata MCP · HubHive · shipments-get');
        expect(screen.getByRole('button', { name: 'MCP · HubHive' })).toBeInTheDocument();
        expect(screen.getByTestId('agent-activity-bar')).toHaveAttribute('data-state', 'active');
    });

    it('updates one order card, keeps it in the final reply and respects fresh history', () => {
        const user = message(101, 'user', 'Stato ordini A-101, B-102 e C-103?', { agent_run_id: 'run-1' });
        const onOpenSource = vi.fn();
        const orders = [
            { id: 'A-101', outcome: 'verified', current: { status: 'Shipped', source: 'ERP', observed_at: null, execution_id: 1 }, emails: [] },
            { id: 'B-102', outcome: 'unverified', current: null, emails: [] },
            { id: 'C-103', outcome: 'unverified', current: null, emails: [] },
        ];
        const first: AgentRunEvent = { ...completedEvent, type: 'research.orders', sequence: 10,
            data: { order_lookup: { verified: 1, knowledge: 'pending', orders } } };
        const citation = { document_id: 10, title: 'Aggiornamento ordini', source_path: null };
        const finalOrders = [
            { ...orders[0], different_statuses: true,
                emails: [{ date: '2026-10-12T10:00:00+00:00', quote: 'Order A-101: Pending', citation }] },
            { ...orders[1], outcome: 'verified', current: { ...orders[0].current, status: 'Pending' } },
            { ...orders[2], outcome: 'failed' },
        ];
        const updated: AgentRunEvent = { ...first, sequence: 11,
            data: { order_lookup: { verified: 2, knowledge: 'searched', orders: finalOrders } } };
        const done: AgentRunEvent = { ...updated, type: 'run.partial', sequence: 12 };
        const assistant = (event: AgentRunEvent) => message(102, 'assistant', 'Ricerca ordini terminata.', {
            agent_run_id: 'run-1', agent_activity: [event],
        });
        const client = new QueryClient();
        const view = (events: AgentRunEvent[], history?: AgentRunEvent) => <QueryClientProvider client={client}>
            <MessageThread conversationId={4} messages={history ? [user, assistant(history)] : [user]}
                sdkStatus={history ? 'ready' : 'streaming'} activeAgentRunId={history ? null : 'run-1'}
                agentEvents={events} onOpenSource={onOpenSource} />
        </QueryClientProvider>;
        const { rerender } = render(view([first]));
        const card = within(screen.getByTestId('agent-order-lookup'));
        expect(card.getByRole('status')).toHaveTextContent('1 di 3 verificati · ricerca in corso');
        expect(card.getByRole('heading', { name: 'A-101' })).toBeVisible();
        expect(card.queryByRole('heading', { name: 'B-102' })).toBeNull();

        rerender(view([first, updated]));
        expect(card.getAllByRole('heading', { name: 'A-101' })).toHaveLength(1);
        expect(card.getByText('Shipped')).toBeVisible();
        expect(card.getByText('Order A-101: Pending')).toBeVisible();
        const source = card.getByRole('button', { name: 'Aggiornamento ordini' });
        source.focus();
        expect(source).toHaveFocus();
        fireEvent.click(source);
        expect(onOpenSource).toHaveBeenCalledWith(citation);

        rerender(view([first, updated, done], done));
        expect(screen.getAllByTestId('agent-order-lookup')).toHaveLength(1);
        const reply = within(screen.getByTestId('chat-message-102'));
        expect(reply.getByText('Ricerca ordini terminata.')).toBeVisible();
        expect(reply.getByText('Consultazione API fallita')).toBeVisible();
        expect(reply.getByText('2 di 3 verificati')).toBeVisible();
        rerender(view([first, updated, done], { ...done, data: { order_lookup: null } }));
        expect(screen.queryByTestId('agent-order-lookup')).toBeNull();
    });

    it('presents failures through the shared destructive alert structure', () => {
        const user = message(30, 'user', 'Mostrami gli ultimi ordini.');

        renderThread(
            <MessageThread
                conversationId={4}
                messages={[user]}
                sdkStatus="error"
                error={new Error('The live source did not respond.')}
            />,
        );

        const alert = screen.getByTestId('chat-thread-error');
        expect(alert).toHaveAttribute('data-variant', 'destructive');
        expect(alert).toHaveTextContent('We couldn’t complete that request');
        expect(alert).toHaveTextContent('The live source did not respond.');
        expect(alert.querySelector('[data-slot="alert-icon"]')).not.toBeNull();
    });

    it('keeps the interrupted research visible without a false ready badge after stream failure', () => {
        const started = { ...completedEvent, type: 'research.planned', sequence: 1,
            data: { tasks: [{ id: 0, question: 'Hub?' }, { id: 1, question: 'Spedizione?' }] } };
        renderThread(<MessageThread conversationId={4}
            messages={[message(30, 'user', 'Hub e spedizione', { agent_run_id: 'run-1' })]}
            sdkStatus="error" error={new Error('Event stream disconnected')}
            activeAgentRunId="run-1" agentEvents={[started]} />);
        expect(within(screen.getByTestId('agent-activity-bar')).getByRole('status')).toHaveTextContent('Aggiornamenti interrotti');
        expect(screen.getByTestId('chat-thread-error')).toHaveTextContent('Event stream disconnected');
        expect(screen.queryByText('Risultato pronto')).not.toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Informazioni sulla risposta' }));
        expect(screen.getByTestId('agent-research-tasks')).toHaveTextContent('Hub?');
    });
});
