import { useQuery } from '@tanstack/react-query';
import { useNavigate, useSearch } from '@tanstack/react-router';
import { SelectField, SelectOption } from '@/components/ui/select-field';
import { useTeamStore } from '../../../lib/team-store';
import { useUiTranslation } from '../../../lib/ui-locale';
import { CitationDocumentModal } from '../../chat/CitationDocumentModal';
import { ProjectManualPage } from '../../kb-browse/ProjectManualPage';
import { useProjectManual } from '../../kb-browse/use-project-manual';
import { adminKbApi } from '../admin.api';

export function ProjectManualView() {
    const { t } = useUiTranslation();
    const team = useTeamStore((state) => state.currentTeam);
    const route = '/app/$teamHash/admin/kb/project-manual' as const;
    const search = useSearch({ from: route });
    const navigate = useNavigate({ from: route });
    const projectsQuery = useQuery({ queryKey: ['admin-kb-projects', team], queryFn: adminKbApi.projects });
    const projects = (projectsQuery.data?.projects ?? []).filter((key) => key !== '*');
    const project = search.project && projects.includes(search.project) ? search.project : '';
    const { page } = useProjectManual(project);
    const source = page.manual?.sections.flatMap((section) => section.entries)
        .find((entry) => entry.document_id === search.doc);
    const selectProject = (project: string) => void navigate({ search: project ? { project } : {}, replace: true, resetScroll: false });

    return (
        <>
            <ProjectManualPage
                {...page}
                heading="Project handbook"
                project={project}
                onOpenSource={(doc) => void navigate({ search: { project, doc }, resetScroll: false })}
                projectPicker={
                    <div className="kb-project-manual-picker">
                        <label htmlFor="admin-project-manual-project">{t('Project')}</label>
                        <SelectField id="admin-project-manual-project" value={project} onValueChange={selectProject}
                            disabled={projectsQuery.isLoading || projects.length === 0}>
                            <SelectOption value="">{t('Select a project…')}</SelectOption>
                            {projects.map((key) => <SelectOption key={key} value={key}>{key}</SelectOption>)}
                        </SelectField>
                        {projectsQuery.isError && <p role="alert" className="kb-browse-hint">{t('The project list could not be loaded.')}</p>}
                    </div>
                }
            />
            {source && (
                <CitationDocumentModal
                    citation={{ document_id: source.document_id, title: source.title, source_path: null, project_key: project }}
                    onClose={() => selectProject(project)}
                />
            )}
        </>
    );
}
