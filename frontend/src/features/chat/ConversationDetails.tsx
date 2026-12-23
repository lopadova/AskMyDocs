import { useState } from 'react';
import { FileText, Braces, PanelRightClose, Truck, PackageCheck } from 'lucide-react';
import { ObjectWidget, OrderCard, ShipmentCard, type SurfaceObject, type Definition } from '@ui4/workbench-react';
import '@ui4/workbench-react/style.css';
import { Button } from '../../components/Button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '../../components/ui/dialog';
import { useUiTranslation } from '../../lib/ui-locale';
import type { MessageCitation, VerifiedResearchObject } from './chat.api';
import { getCitations, getToolSources } from './message-shape-adapters';
import { ToolSourceModal } from './ToolSourceModal';
import type { TurnSource, VerifiedTurn } from './verified-turn';

export function ConversationDetails({ turn, conversationId, mobile, onClose, onOpenSource }: {
    turn: VerifiedTurn;
    conversationId: number;
    mobile: boolean;
    onClose: () => void;
    onOpenSource?: (citation: MessageCitation) => void;
}) {
    const { locale, t } = useUiTranslation();
    const [openedTool, setOpenedTool] = useState<Extract<TurnSource, { kind: 'api' }> | null>(null);
    const italian = locale === 'it';
    const title = italian ? 'Dettagli della risposta' : 'Answer details';
    const finalKeys = turn.final ? new Set([
        ...getCitations(turn.final).map((citation) => `document:${citation.document_id}`),
        ...getToolSources(turn.final).map((source) => `api:${source.execution_id}`),
    ]) : null;
    const sources = [...turn.sources].filter(([key]) => !finalKeys || finalKeys.has(key));
    const open = (source: TurnSource) => {
        if (source.kind === 'document') onOpenSource?.(source.citation);
        else if (source.messageId !== null) setOpenedTool(source);
    };
    const content = <div className="conversation-details-body" data-testid="conversation-details-body">
        {[...turn.objects.values()].filter((object) => !finalKeys || object.sources.every((id) => finalKeys.has(id))).map((object) => <div key={object.id} className="conversation-detail-card">
            <ResearchObjectCard value={object} locale={italian ? 'it' : 'en'} />
            <div className="conversation-detail-card-sources">{object.sources.map((key) => {
                const source = turn.sources.get(key);
                return source && <Button key={key} variant="quiet" size="sm" onClick={() => open(source)} disabled={source.kind === 'api' ? source.messageId === null : !onOpenSource}>
                    {t('Sources')} [{source.number}]
                </Button>;
            })}</div>
        </div>)}
        {sources.length > 0 && <section className="conversation-detail-sources" aria-label={t('Sources')}>
            <h3>{t('Sources')} · {sources.length}</h3>
            {sources.map(([key, source]) => <Button key={key} variant="quiet" size="md" className="conversation-detail-source"
                disabled={source.kind === 'document' ? !onOpenSource : source.messageId === null}
                leadingIcon={source.kind === 'document' ? <FileText size={16} aria-hidden /> : <Braces size={16} aria-hidden />}
                onClick={() => open(source)}><span className="conversation-detail-source-num">[{source.number}]</span>
                <span>{source.kind === 'document' ? source.citation.title : source.source.display_name ?? source.source.tool}</span>
            </Button>)}
        </section>}
    </div>;
    return <>
        {mobile ? <Dialog open onOpenChange={(value) => { if (!value) onClose(); }}>
            <DialogContent className="conversation-details-drawer" showCloseButton={false}>
                <header className="conversation-details-heading"><DialogTitle>{title}</DialogTitle>
                    <Button variant="quiet" size="sm" iconOnly aria-label={t('Close')} onClick={onClose}><PanelRightClose size={17} /></Button>
                </header>
                <DialogDescription className="sr-only">{t('Sources')}</DialogDescription>
                {content}
            </DialogContent>
        </Dialog> : <aside className="conversation-details" aria-label={title} data-testid="conversation-details">
            <header className="conversation-details-heading"><h2>{title}</h2>
                <Button variant="quiet" size="sm" iconOnly aria-label={t('Close')} onClick={onClose}><PanelRightClose size={17} /></Button>
            </header>
            {content}
        </aside>}
        {openedTool?.messageId != null && <ToolSourceModal source={openedTool.source} messageId={openedTool.messageId} conversationId={conversationId} onClose={() => setOpenedTool(null)} />}
    </>;
}

function ResearchObjectCard({ value, locale }: { value: VerifiedResearchObject; locale: 'it' | 'en' }) {
    const italian = locale === 'it';
    const data = { ...value.data };
    const trackingLink = typeof data.tracking_link === 'string' && /^https?:\/\//i.test(data.tracking_link) ? data.tracking_link : null;
    delete data.tracking_link;
    if (typeof data.total === 'string' && data.currency) data.total = `${data.total} ${data.currency}`;
    const labels: Record<string, string> = italian ? { status: 'Stato', total: 'Totale', currency: 'Valuta', date: 'Data', reason: 'Causale', carrier: 'Corriere', tracking_number: 'Numero tracking' }
        : { status: 'Status', total: 'Total', currency: 'Currency', date: 'Date', reason: 'Reason', carrier: 'Carrier', tracking_number: 'Tracking number' };
    const definition: Definition = { type: value.type, title: value.reference, actions: [], schema: { type: 'object', properties: Object.fromEntries(Object.entries(labels).map(([key, title]) => [key, { title }])) } };
    if (value.type === 'order' && typeof data.status === 'string' && ['shipped', 'spedito'].includes(data.status.toLowerCase())) data.status = 'dispatched';
    if (value.type === 'return' && typeof data.status === 'string' && data.status.toLowerCase() === 'confirmed') data.status = italian ? 'Confermato' : 'Confirmed';
    const object: SurfaceObject = { id: value.id, type: value.type, title: value.reference, active: true, data };
    if (value.type === 'order') return <OrderCard object={object} definition={definition} locale={locale} expanded />;
    if (value.type === 'shipment') return <>
        <ShipmentCard object={object} definition={definition} locale={locale} expanded />
        {trackingLink && <a className="conversation-detail-tracking" href={trackingLink} rel="noopener noreferrer" target="_blank"><Truck size={15} aria-hidden />{italian ? 'Apri tracking' : 'Open tracking'}</a>}
    </>;
    return <article className="conversation-detail-return ui4-object-card">
        <header className="ui4-object-card-head"><span className="ui4-object-icon"><PackageCheck size={18} aria-hidden /></span><div className="ui4-object-title"><span>{italian ? 'Reso' : 'Return'}</span><h3>{value.reference}</h3></div></header>
        <div className="ui4-object-body"><ObjectWidget object={object} definition={definition} locale={locale} expanded /></div>
    </article>;
}
