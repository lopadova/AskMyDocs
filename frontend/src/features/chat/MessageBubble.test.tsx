import { render, screen } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { ReactElement } from 'react';
import { describe, expect, it, vi } from 'vitest';
import type { Message } from './chat.api';
import { MessageBubble } from './MessageBubble';

function renderWithClient(ui: ReactElement) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    return render(<QueryClientProvider client={client}>{ui}</QueryClientProvider>);
}

describe('MessageBubble', () => {
    it('shows verified interim facts as a compact update with optional sources and no answer actions', () => {
        const message: Message = { id: 126, role: 'assistant', content: 'Il reso si richiede dal sito.',
            metadata: { session_interim: true, grounding: { status: 'grounded', route: 'verified_research' },
                provider: 'agent', model: 'test', search_stats: { kb_searches: 3, tool_calls: 0 } },
            rating: null, created_at: '2026-09-30T09:00:00+00:00' };
        const { container } = renderWithClient(<MessageBubble conversationId={8} message={message} onRegenerate={vi.fn()} />);
        expect(screen.getByTestId('chat-message-126')).toHaveAttribute('data-interim', 'true');
        expect(screen.getByTestId('chat-message-126-body')).toHaveTextContent(message.content);
        expect(container.querySelector('.chat-research-update')).toBeInTheDocument();
        expect(container.querySelector('.chat-message-footer')).not.toBeInTheDocument();
        expect(screen.queryByTestId('chat-message-126-provider-model')).not.toBeInTheDocument();
    });

    it('keeps verified findings visible during research and collapses them once the final answer is present', () => {
        const message: Message = { id: 128, role: 'assistant', content: 'L’ordine è spedito.',
            metadata: { session_interim: true, grounding: { status: 'grounded', route: 'verified_research' } },
            rating: null, created_at: '2026-09-30T09:00:00+00:00' };
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        const { container, rerender } = render(<QueryClientProvider client={client}><MessageBubble conversationId={8} message={message} researchActive /></QueryClientProvider>);
        expect(screen.getByTestId('chat-message-128-body')).toBeVisible();
        expect(container.querySelector('.chat-research-update-label')).toBeInTheDocument();
        rerender(<QueryClientProvider client={client}><MessageBubble conversationId={8} message={message} researchComplete /></QueryClientProvider>);
        const disclosure = container.querySelector('details');
        expect(disclosure).not.toHaveAttribute('open');
        expect(disclosure).toHaveTextContent(message.content);
    });

    it('keeps older raw retrieval messages folded until the user expands them', () => {
        const message: Message = { id: 127, role: 'assistant', content: 'Raw email header and unrelated text.',
            metadata: { session_interim: true, grounding: { status: 'host_verified', reason: 'research_observation' } },
            rating: null, created_at: '2026-09-30T09:00:00+00:00' };
        const { container } = renderWithClient(<MessageBubble conversationId={8} message={message} />);
        const disclosure = container.querySelector('details');
        expect(disclosure).toBeInTheDocument();
        expect(disclosure).not.toHaveAttribute('open');
        expect(disclosure).toHaveTextContent(message.content);
        expect(container.querySelector('.chat-message-footer')).not.toBeInTheDocument();
    });

    it('shows a subtle final synthesis status for verified fallback replies', () => {
        const message: Message = { id: 129, role: 'assistant', content: 'L’ordine è spedito.',
            metadata: { grounding: { status: 'grounded', route: 'verified_research', reason: 'verified_findings_fallback' } },
            rating: null, created_at: '2026-09-30T09:00:00+00:00' };
        renderWithClient(<MessageBubble conversationId={8} message={message} />);
        expect(screen.getByTestId('chat-message-129-body')).toHaveTextContent(message.content);
        expect(screen.getByText('Verified findings · final synthesis incomplete')).toBeInTheDocument();
    });

    it('uses the same answer typography for persisted and streaming replies', () => {
        const content = '## Spedizione\n\nIl codice è `RL-TRACK-9355`.\n\n## Cliente\n\nVeronica Longo.';
        const message: Message = { id: 125, role: 'assistant', content, metadata: null, rating: null, created_at: '2026-09-30T09:00:00+00:00' };
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        const { container, rerender } = render(<QueryClientProvider client={client}><MessageBubble conversationId={8} message={message} /></QueryClientProvider>);
        expect(container.querySelector('.markdown-body--answer')).toBeInTheDocument();
        expect(screen.getAllByRole('heading', { level: 2 })).toHaveLength(2);
        rerender(<QueryClientProvider client={client}><MessageBubble conversationId={8} streaming message={{ id: '125', role: 'assistant', parts: [{ type: 'text', text: content }] }} /></QueryClientProvider>);
        expect(container.querySelector('.markdown-body--answer')).toBeInTheDocument();
        expect(screen.getAllByRole('heading', { level: 2 })).toHaveLength(2);
    });

    it('hides the model JSON and renders a readable selection receipt', () => {
        const message: Message = {
            id: 120,
            role: 'user',
            content: 'I selected this row:\n\n```json\n{"public_id":"ORDER-77","status":"in_transit"}\n```',
            metadata: {
                locale: 'it-IT',
                agent_selection: {
                    row_key: 'ORDER-77',
                    label: 'In transito',
                    record: {
                        public_id: 'ORDER-77',
                        status: 'in_transit',
                        label: 'In transito',
                        location: 'München',
                        occurred_at: '2026-08-21T09:00:00+00:00',
                    },
                    display: {
                        title: 'In transito',
                        fields: [
                            { key: 'status', label: 'Stato', value: 'in_transit' },
                            { key: 'label', label: 'Etichetta', value: 'In transito' },
                            { key: 'location', label: 'Località', value: 'München' },
                            { key: 'occurred_at', label: 'Data evento', value: '2026-08-21T09:00:00+00:00' },
                            { key: 'public_id', label: 'ID pubblico', value: 'ORDER-77' },
                        ],
                    },
                },
            },
            rating: null,
            created_at: '2026-08-21T09:00:00+00:00',
        };

        render(
            <MessageBubble
                conversationId={8}
                message={message}
                onEditSubmit={vi.fn()}
            />,
        );

        expect(screen.getByTestId('agent-selection-receipt')).toBeInTheDocument();
        expect(screen.getByText('Selezione effettuata')).toBeInTheDocument();
        expect(screen.getByText('In transito')).toBeInTheDocument();
        expect(screen.getByText('München')).toBeInTheDocument();
        expect(screen.getByText('ORDER-77')).toBeInTheDocument();
        expect(screen.queryByText(/public_id/)).not.toBeInTheDocument();
        expect(screen.queryByText(/```json/)).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Edit your message' })).not.toBeInTheDocument();
    });

    it('masks legacy selection JSON using the redacted record as a fallback', () => {
        const message: Message = {
            id: 121,
            role: 'user',
            content: '```json\n{"name":"Alice","api_key":"[REDACTED]"}\n```',
            metadata: {
                agent_selection: {
                    row_key: 'alice',
                    label: 'Alice',
                    record: { name: 'Alice', email: 'alice@example.test', api_key: '[REDACTED]' },
                },
            },
            rating: null,
            created_at: '2026-08-21T09:00:00+00:00',
        };

        renderWithClient(<MessageBubble conversationId={8} message={message} />);

        expect(screen.getByText('Selection saved')).toBeInTheDocument();
        expect(screen.getByText('alice@example.test')).toBeInTheDocument();
        expect(screen.queryByText('[REDACTED]')).not.toBeInTheDocument();
        expect(screen.queryByText(/api_key/)).not.toBeInTheDocument();
    });

    it('uses a semantic, neutral agent avatar for assistant replies', () => {
        const message: Message = {
            id: 122,
            role: 'assistant',
            content: 'Done.',
            metadata: null,
            rating: null,
            created_at: '2026-08-21T09:00:00+00:00',
        };

        renderWithClient(<MessageBubble conversationId={8} message={message} />);

        expect(screen.getByTestId('chat-agent-avatar')).toHaveClass('chat-agent-avatar');
        expect(screen.getByTestId('chat-agent-avatar')).toHaveAttribute('data-agent-mark', 'sparkles');
        expect(screen.getByTestId('chat-agent-avatar').querySelector('svg')).toBeInTheDocument();
    });
});
