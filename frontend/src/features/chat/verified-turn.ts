import type { MessageCitation, MessageMetadata, ToolSource, VerifiedResearchObject } from './chat.api';
import { getAgentRunId, getCitations, getMessageId, getTextContent, getToolSources, type RenderableMessage } from './message-shape-adapters';

export type TurnSource = { number: number } & (
    { kind: 'document'; citation: MessageCitation } |
    { kind: 'api'; source: ToolSource; messageId: number | null }
);

export interface VerifiedTurn {
    runId: string;
    updates: RenderableMessage[];
    final: RenderableMessage | null;
    sources: Map<string, TurnSource>;
    objects: Map<string, VerifiedResearchObject>;
}

export const messageMetadata = (message: RenderableMessage) => message.metadata as MessageMetadata | null | undefined;
export const isVerifiedUpdate = (message: RenderableMessage) => Boolean(messageMetadata(message)?.session_interim
    && messageMetadata(message)?.grounding?.route === 'verified_research');

/** The order is the persisted message order. Existing references keep their numbers as facts arrive. */
export function verifiedTurns(messages: RenderableMessage[]): Map<string, VerifiedTurn> {
    const turns = new Map<string, VerifiedTurn>();
    for (const message of messages) {
        const runId = getAgentRunId(message);
        if (message.role !== 'assistant' || !runId) continue;
        let turn = turns.get(runId);
        if (!turn) {
            turn = { runId, updates: [], final: null, sources: new Map(), objects: new Map() };
            turns.set(runId, turn);
        }
        const meta = messageMetadata(message);
        if (meta?.session_interim) turn.updates.push(message);
        else turn.final = message;
        for (const citation of getCitations(message)) {
            if (citation.document_id == null) continue;
            const key = `document:${citation.document_id}`;
            const previous = turn.sources.get(key);
            turn.sources.set(key, { kind: 'document', citation, number: previous?.number ?? turn.sources.size + 1 });
        }
        for (const source of getToolSources(message)) {
            const key = `api:${source.execution_id}`;
            const previous = turn.sources.get(key);
            const messageId = getMessageId(message);
            turn.sources.set(key, { kind: 'api', source, messageId: typeof messageId === 'number' ? messageId : null,
                number: previous?.number ?? turn.sources.size + 1 });
        }
        // A final answer replaces the provisional object list.
        if (!meta?.session_interim) turn.objects.clear();
        if (meta?.grounding?.route !== 'verified_research') continue;
        const messageSourceIds = new Set([...getCitations(message).map((citation) => `document:${citation.document_id}`), ...getToolSources(message).map((source) => `api:${source.execution_id}`)]);
        for (const object of meta.grounding.verified_objects ?? []) {
            if (!object.sources.length || !object.sources.every((id) => messageSourceIds.has(id))) continue;
            const previous = turn.objects.get(object.id);
            turn.objects.set(object.id, { ...object, data: { ...previous?.data, ...object.data },
                sources: [...new Set([...(previous?.sources ?? []), ...object.sources])] });
        }
    }
    return turns;
}

export function answerBlocks(message: RenderableMessage) {
    const grounding = messageMetadata(message)?.grounding;
    const blocks = grounding?.verified_blocks;
    if (grounding?.route === 'verified_composition' && grounding.status === 'grounded' && Array.isArray(blocks)) {
        const layout = blocks.map((block) => block?.section).join(',');
        if (!['translation,draft,explanation', 'draft,explanation'].includes(layout)
            || !blocks.every((block) => /^[a-z]{2,3}$/.test(block?.language ?? ''))) return null;
    } else if (grounding?.route !== 'verified_research') return null;
    return Array.isArray(blocks) && blocks.length > 0 && blocks.every((block) => typeof block.text === 'string' && Array.isArray(block.sources))
        && blocks.map((block) => block.text).join('\n\n') === getTextContent(message) ? blocks : null;
}

export function visibleUpdates(updates: RenderableMessage[]) {
    for (let index = updates.length - 1; index >= 0; index--) {
        const message = updates[index];
        if (isVerifiedUpdate(message) && messageMetadata(message)?.grounding?.reason === 'verified_draft'
            && answerBlocks(message) !== null) return updates.slice(index);
    }
    return updates;
}

export function synthesisStatus(type: string | undefined, italian: boolean) {
    switch (type) {
        case 'research.reviewing':
        case 'synthesis.reviewing': return italian ? 'Ricontrollo la corrispondenza' : 'Reviewing correspondence';
        case 'synthesis.snapshot':
        case 'synthesis.writing': return italian ? 'Preparo la risposta' : 'Writing the answer';
        case 'synthesis.verifying': return italian ? 'Verifico dati e citazioni' : 'Checking facts and citations';
        case 'synthesis.repairing': return italian ? 'Completo la risposta' : 'Refining the answer';
        default: return italian ? 'Informazioni verificate · ricerca in corso' : 'Verified information · searching';
    }
}
