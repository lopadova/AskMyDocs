import type { MouseEvent } from 'react';
import { useUiTranslation } from '../../lib/ui-locale';
import type { ProjectManual } from './kb-browse.api';

const sectionTitles = {
    overview: 'Overview',
    procedures: 'Procedures',
    decisions: 'Decisions',
    metrics: 'Documented KPIs',
    recent: 'Recently imported',
} as const;

interface Props {
    project: string;
    manual?: ProjectManual | null;
    loading: boolean;
    failed: boolean;
    onOpenSource: (id: number) => void;
}

export function ProjectManualPage({ project, manual, loading, failed, onOpenSource }: Props) {
    const { t, locale } = useUiTranslation();
    const date = new Intl.DateTimeFormat(locale, { dateStyle: 'medium' });

    function openSource(event: MouseEvent<HTMLAnchorElement>, id: number) {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        onOpenSource(id);
    }

    return (
        <article className="kb-browse-document kb-project-manual" data-testid="project-manual">
            <header>
                <h1>{t('Project manual')}</h1>
                {manual?.updated_at && (
                    <p className="kb-browse-hint">{t('Updated')} <time dateTime={manual.updated_at}>{date.format(new Date(manual.updated_at))}</time></p>
                )}
            </header>
            {loading && <p role="status">{t('Loading the project manual…')}</p>}
            {failed && <p role="alert">{t('The manual could not be opened. You can still browse the project documents.')}</p>}
            {manual?.status === 'updating' && <p role="status">{t('The manual is being prepared. You can browse the documents meanwhile.')}</p>}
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
