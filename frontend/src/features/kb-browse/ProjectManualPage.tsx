import type { MouseEvent, ReactNode } from 'react';
import { Button } from '../../components/Button';
import { useUiTranslation } from '../../lib/ui-locale';
import type { ProjectManual } from './kb-browse.api';

const sectionTitles = {
    overview: 'Overview',
    procedures: 'Procedures',
    decisions: 'Decisions',
    metrics: 'Documented KPIs',
    recent: 'Recently imported',
} as const;

export interface ProjectManualPageProps {
    project: string;
    heading?: string;
    projectPicker?: ReactNode;
    manual?: ProjectManual | null;
    loading: boolean;
    failed: boolean;
    onOpenSource: (id: number) => void;
    onRefresh?: () => void;
    refreshBusy?: boolean;
    refreshStatus?: 'queued' | 'finished' | 'current' | 'error';
}

export function ProjectManualPage({ project, heading = 'Project manual', projectPicker, manual, loading, failed, onOpenSource, onRefresh, refreshBusy, refreshStatus }: ProjectManualPageProps) {
    const { t, locale } = useUiTranslation();
    const date = new Intl.DateTimeFormat(locale, { dateStyle: 'medium' });

    function openSource(event: MouseEvent<HTMLAnchorElement>, id: number) {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        onOpenSource(id);
    }

    return (
        <article className="kb-browse-document kb-project-manual" data-testid="project-manual">
            <header className="kb-project-manual-header">
                <div>
                    <h1>{t(heading)}</h1>
                    {manual?.updated_at && (
                        <p className="kb-browse-hint">{t('Updated')} <time dateTime={manual.updated_at}>{date.format(new Date(manual.updated_at))}</time></p>
                    )}
                    {projectPicker}
                </div>
                {onRefresh && (
                    <div className="kb-project-manual-refresh">
                        <Button variant="secondary" size="sm" onClick={onRefresh} busy={refreshBusy} aria-describedby="project-manual-refresh-help">
                            {t(manual?.status === 'ready' ? 'Update manual' : 'Create manual')}
                        </Button>
                        <span className="kb-browse-hint" id="project-manual-refresh-help">
                            {t(manual?.status === 'not_enabled'
                                ? 'Uses indexed documents and makes the manual available to the project chat.'
                                : 'Uses documents already indexed.')}
                        </span>
                    </div>
                )}
            </header>
            {refreshStatus === 'queued' && <p className="kb-browse-hint" role="status">{t('Manual update requested.')}</p>}
            {refreshStatus === 'finished' && <p className="kb-browse-hint" role="status">{t('Manual update finished.')}</p>}
            {refreshStatus === 'current' && <p className="kb-browse-hint" role="status">
                {t(manual?.status === 'empty' ? 'No indexed passages are available for this manual.' : 'The manual is up to date.')}
            </p>}
            {refreshStatus === 'error' && <p className="kb-browse-hint" role="alert">{t('Could not queue the manual update. Try again.')}</p>}
            {loading && <p role="status">{t('Loading the project manual…')}</p>}
            {failed && <p role="alert">{t('The manual could not be opened. You can still browse the project documents.')}</p>}
            {manual?.status === 'updating' && !onRefresh && <p role="status">{t('The manual is being prepared. You can browse the documents meanwhile.')}</p>}
            {manual?.status === 'empty' && <p>{t('There are no readable passages in this manual yet.')}</p>}
            {manual?.sections.length ? (
                <>
                    <nav aria-label={t('Manual contents')}>
                        <ul>
                            {manual.sections.map(({ key }) => <li key={key}><a href={`#manual-${key}`}>{t(sectionTitles[key])}</a></li>)}
                        </ul>
                    </nav>
                    {manual.sections.map(({ key, entries }) => (
                        <section key={key} aria-labelledby={`manual-${key}`}>
                            <h2 id={`manual-${key}`}>{t(sectionTitles[key])}</h2>
                            {entries.map((entry) => (
                                <div className="kb-project-manual-entry" key={entry.id}>
                                    {entry.heading && <h3>{entry.heading}</h3>}
                                    <p className="kb-project-manual-passage">{entry.text}</p>
                                    <p className="kb-project-manual-source">
                                        <a href={`?project=${encodeURIComponent(project)}&doc=${entry.document_id}`} onClick={(event) => openSource(event, entry.document_id)}>
                                            {entry.title || t('Open source')}
                                        </a>
                                        {key === 'recent' && entry.imported_at && <time dateTime={entry.imported_at}>{date.format(new Date(entry.imported_at))}</time>}
                                    </p>
                                </div>
                            ))}
                        </section>
                    ))}
                </>
            ) : null}
        </article>
    );
}
