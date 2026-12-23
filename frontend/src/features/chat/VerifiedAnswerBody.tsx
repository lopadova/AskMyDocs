import { ReplySection } from './ReplySection';
import { Button } from '../../components/Button';
import { useUiTranslation } from '../../lib/ui-locale';
import { Markdown } from '../../lib/markdown';
import type { MessageCitation, ToolSource } from './chat.api';
import type { RenderableMessage } from './message-shape-adapters';
import { getCitations, getTextContent, getToolSources } from './message-shape-adapters';
import { answerBlocks, messageMetadata, type TurnSource } from './verified-turn';

export function VerifiedAnswerBody({ message, projectKey, sources, onOpenSource, onOpenToolSource }: {
    message: RenderableMessage;
    projectKey?: string | null;
    sources?: Map<string, TurnSource>;
    onOpenSource?: (citation: MessageCitation) => void;
    onOpenToolSource?: (source: ToolSource) => void;
}) {
    const { t } = useUiTranslation();
    const blocks = answerBlocks(message);
    const reply = messageMetadata(message)?.grounding?.route === 'verified_composition';
    if (!blocks || (!sources && !reply)) return <Markdown source={getTextContent(message)} project={projectKey ?? undefined} variant="answer" />;
    // Refuse to render a reference not present on the particular persisted message.
    const docs = new Map(getCitations(message).map((citation) => [`document:${citation.document_id}`, citation]));
    const api = new Map(getToolSources(message).map((source) => [`api:${source.execution_id}`, source]));
    return <div className="verified-answer-blocks">{blocks.map((block, index) => <div className="verified-answer-block" key={index}>
        {reply ? <ReplySection key={block.text} block={block} /> : <Markdown source={block.text} project={projectKey ?? undefined} variant="answer" />}
        <div className="verified-inline-sources">{[...new Set(block.sources)].map((key) => {
            const entry = sources?.get(key);
            const citation = docs.get(key);
            const tool = api.get(key);
            if (!entry || (!citation && !tool)) return null;
            const title = citation?.title ?? tool?.display_name ?? tool?.tool ?? '';
            const open = citation && onOpenSource ? () => onOpenSource(citation) : tool && onOpenToolSource ? () => onOpenToolSource(tool) : undefined;
            return <Button key={key} className="verified-inline-source" variant="quiet" size="sm" disabled={!open} onClick={open}
                title={title} aria-label={`${t('Sources')} ${entry.number}: ${title}`}>[{entry.number}]</Button>;
        })}</div>
    </div>)}</div>;
}
