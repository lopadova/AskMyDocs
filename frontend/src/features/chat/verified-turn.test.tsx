import { render, screen, within, fireEvent } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { describe, it, expect, vi } from 'vitest';
import { MessageThread } from './MessageThread';
import type { Message, MessageMetadata } from './chat.api';

const run = 'synthetic-order-run';
const msg = (id: number, role: Message['role'], content: string, metadata: MessageMetadata): Message => ({ id, role, content, metadata, rating: null, created_at: '2026-01-01T10:00:00Z' });
const user = msg(1, 'user', 'Where is my order?', { agent_run_id: run });
const api = { execution_id: 7, tool: 'orders', display_name: 'Order API', kind: 'api' };
const doc = { document_id: 21, title: 'Return guidance', source_path: 'return-guidance.md' };
const first = msg(2, 'assistant', 'Order DEMO-1 is shipped.', { agent_run_id: run, session_interim: true, tool_sources: [api],
    grounding: { route: 'verified_research', status: 'grounded', verified_blocks: [{ text: 'Order DEMO-1 is shipped.', sources: ['api:7'] }],
        verified_objects: [{ id: 'order:7:0', type: 'order', reference: 'DEMO-1', data: { status: 'shipped', total: 45, currency: 'EUR' }, sources: ['api:7'] }] } });
const second = msg(3, 'assistant', 'Return via the portal.', { agent_run_id: run, session_interim: true, citations: [doc],
    grounding: { route: 'verified_research', status: 'grounded', verified_blocks: [{ text: 'Return via the portal.', sources: ['document:21'] }] } });
const final = msg(4, 'assistant', 'Your order has shipped.\n\nUse the return portal.', { agent_run_id: run, citations: [doc], tool_sources: [api],
    grounding: { route: 'verified_research', status: 'grounded', verified_blocks: [
        { text: 'Your order has shipped.', sources: ['api:7'] }, { text: 'Use the return portal.', sources: ['document:21'] },
    ], verified_objects: first.metadata?.grounding?.verified_objects } });

function renderConversation(messages: Message[], width: number, onOpenSource = vi.fn()) {
    Object.defineProperty(window, 'innerWidth', { configurable: true, value: width });
    Object.defineProperty(window, 'matchMedia', { configurable: true, value: vi.fn(() => ({ matches: width >= 1100, addEventListener: vi.fn(), removeEventListener: vi.fn() })) });
    Object.defineProperty(HTMLElement.prototype, 'scrollTo', { configurable: true, value: vi.fn() });
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const tree = (rows: Message[]) => <QueryClientProvider client={client}><MessageThread conversationId={11} messages={rows} sdkStatus={rows.includes(final) ? 'ready' : 'streaming'} activeAgentRunId={run} onOpenSource={onOpenSource} /></QueryClientProvider>;
    const rendered = render(tree(messages));
    return { ...rendered, replace: (rows: Message[]) => rendered.rerender(tree(rows)), onOpenSource };
}

describe('Verified conversation presentation', () => {
    it('streams one live answer for this turn only and replaces it on finalization', () => {
        const client = new QueryClient();
        const tree = (rows: Message[], text: string) => <QueryClientProvider client={client}>
            <MessageThread conversationId={11} messages={rows} sdkStatus="streaming" activeAgentRunId={run}
                agentEvents={[run, 'another-run'].map((run_id, i) => ({ run_id, conversation_id: 11,
                    type: 'synthesis.snapshot', phase: 'synthesis', sequence: 10, locale: 'en', message_key: null,
                    data: { text: i ? 'Unrelated' : text }, message: null, progress: null, can_cancel: true, message_params: {}, created_at: null }))} />
        </QueryClientProvider>;
        Object.defineProperty(HTMLElement.prototype, 'scrollTo', { configurable: true, value: vi.fn() });
        const view = render(tree([user], 'First paragraph.'));
        expect(screen.getByTestId('synthesis-stream')).toHaveTextContent('First paragraph.');
        view.rerender(tree([user, first], 'First paragraph. Second paragraph.'));
        expect(screen.getByTestId('synthesis-stream')).toHaveTextContent('First paragraph. Second paragraph.');
        expect(screen.queryByText('Unrelated')).not.toBeInTheDocument();
        view.rerender(tree([user, first, final], 'Old text'));
        expect(screen.queryByTestId('synthesis-stream')).not.toBeInTheDocument();
        expect(screen.getByText('Your order has shipped.')).toBeVisible();
    });

    it('replaces findings with a supported provisional answer and retains later evidence', () => {
        const draft = msg(5, 'assistant', final.content, { ...final.metadata!, session_interim: true,
            grounding: { ...final.metadata!.grounding!, reason: 'verified_draft' } });
        const view = renderConversation([user, first, draft], 1400);
        const turn = screen.getByTestId(`verified-turn-${run}`);
        expect(turn).not.toHaveTextContent(first.content);
        expect(turn).toHaveTextContent('Your order has shipped.');
        view.replace([user, first, draft, second]);
        expect(turn).toHaveTextContent(second.content);
    });

    it('updates one response, keeps source numbers stable and replaces interim content with the final answer', () => {
        const view = renderConversation([user, first], 1400);
        const turn = screen.getByTestId(`verified-turn-${run}`);
        expect(within(turn).getByRole('button', { name: 'Sources 1: Order API' })).toBeVisible();
        expect(screen.getByTestId('conversation-details')).toHaveTextContent('DEMO-1');
        fireEvent.click(within(screen.getByTestId('conversation-details')).getByRole('button', { name: 'Close' }));
        view.replace([user, first, second]);
        expect(screen.getAllByTestId(`verified-turn-${run}`)).toHaveLength(1);
        expect(within(screen.getByTestId(`verified-turn-${run}`)).getByRole('button', { name: 'Sources 2: Return guidance' })).toBeVisible();
        expect(screen.queryByTestId('conversation-details')).not.toBeInTheDocument();
        view.replace([user, first, second, final]);
        expect(screen.getByTestId(`verified-activity-${run}`)).not.toHaveAttribute('open');
        const reply = screen.getByTestId('chat-message-4');
        expect(within(reply).getByRole('button', { name: 'Sources 1: Order API' })).toBeVisible();
        fireEvent.click(within(reply).getByRole('button', { name: 'Sources 2: Return guidance' }));
        expect(view.onOpenSource).toHaveBeenCalledWith(doc);
    });
    it('uses an explicit mobile drawer and removes cards discarded by the final answer', () => {
        const view = renderConversation([user, first, second, final], 500);
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
        fireEvent.click(screen.getAllByRole('button', { name: 'Details' })[0]);
        expect(screen.getByRole('dialog')).toHaveTextContent('DEMO-1');
        fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Close' }));
        const revised = { ...final, metadata: { ...final.metadata!, grounding: { ...final.metadata!.grounding!, verified_objects: [] } } };
        view.replace([user, first, second, revised]);
        fireEvent.click(screen.getAllByRole('button', { name: 'Details' })[0]);
        expect(screen.getByRole('dialog')).not.toHaveTextContent('DEMO-1');
    });
    it('does not render a citation to a source that is absent from the message', () => {
        const wrong = { ...first, metadata: { ...first.metadata!, grounding: { ...first.metadata!.grounding!, verified_blocks: [{ text: first.content, sources: ['document:21'] }] } } };
        renderConversation([user, second, wrong], 500);
        const block = screen.getByTestId('chat-message-2-body');
        expect(block).toHaveTextContent(first.content);
        expect(within(block).queryByRole('button')).not.toBeInTheDocument();
    });
});

describe('Customer reply', () => {
    const draft = 'Guten Tag,\n\nwir verstehen Ihre Anfrage.\nFreundliche Grüße';
    function reply(translated = true) {
        const blocks = [
            ...translated ? [{ section: 'translation' as const, language: 'it', text: 'Buongiorno, comprendiamo la richiesta.' }] : [],
            { section: 'draft' as const, language: 'de', text: draft },
            { section: 'explanation' as const, language: translated ? 'it' : 'de', text: 'Motivazione interna' },
        ].map(block => ({ ...block, sources: ['document:21'] }));
        return msg(8, 'assistant', blocks.map(b => b.text).join('\n\n'), { agent_run_id: run, citations: [doc],
            grounding: { route: 'verified_composition', status: 'grounded', verified_blocks: blocks } });
    }
    it('copies just the recipient text by keyboard and preserves source links on mobile', async () => {
        const { default: userEvent } = await import('@testing-library/user-event');
        const keyboard = userEvent.setup();
        const copy = vi.spyOn(navigator.clipboard, 'writeText').mockResolvedValue();
        const view = renderConversation([user, reply()], 360);
        const body = screen.getByTestId('chat-message-8-body');
        expect([...body.querySelectorAll<HTMLElement>('section [lang]')].map(e => e.lang)).toEqual(['it', 'de', 'it']);
        expect(body.querySelector('.reply-draft [lang]')?.textContent).toBe(draft);
        const button = within(body).getByRole('button', { name: /copy reply|copia risposta/i });
        button.focus();
        await keyboard.keyboard('{Enter}');
        expect(copy).toHaveBeenCalledWith(draft);
        expect(within(body).getByText(/copied|copiata/i)).toBeInTheDocument();
        fireEvent.click(within(body).getAllByTitle(doc.title)[0]);
        expect(view.onOpenSource).toHaveBeenCalledWith(doc);
        copy.mockRestore();
    });
    it('omits translation when unnecessary and reports clipboard errors', async () => {
        const { default: userEvent } = await import('@testing-library/user-event');
        userEvent.setup();
        const copy = vi.spyOn(navigator.clipboard, 'writeText').mockRejectedValue(new Error('denied'));
        renderConversation([user, reply(false)], 1280);
        const body = screen.getByTestId('chat-message-8-body');
        expect(body.querySelectorAll('section')).toHaveLength(2);
        fireEvent.click(within(body).getByRole('button', { name: /copy reply|copia risposta/i }));
        expect(await within(body).findByRole('alert')).toBeInTheDocument();
        copy.mockRestore();
    });
});
