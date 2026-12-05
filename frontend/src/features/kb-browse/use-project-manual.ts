import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTeamStore } from '../../lib/team-store';
import { kbBrowseApi } from './kb-browse.api';
import type { ProjectManualPageProps } from './ProjectManualPage';

export function useProjectManual(project: string) {
    const team = useTeamStore((state) => state.currentTeam);
    const queryClient = useQueryClient();
    const refresh = useMutation({
        mutationKey: ['kb-project-manual-refresh', team, project],
        mutationFn: ({ project }: { team: string; project: string }) => kbBrowseApi.refreshManual(project),
        onSuccess: (_, { team, project }) => queryClient.invalidateQueries({ queryKey: ['kb-project-manual', team, project] }),
    });
    const localRefresh = refresh.variables?.team === team && refresh.variables.project === project;
    const refreshRequested = localRefresh && refresh.data === 'queued';
    const query = useQuery({
        queryKey: ['kb-project-manual', team, project],
        queryFn: () => kbBrowseApi.manual(project),
        enabled: project !== '' && project !== '*',
        retry: false,
        refetchInterval: (query) => query.state.data?.status === 'updating'
            || (refreshRequested && query.state.data?.needs_refresh) ? 10000 : false,
    });
    const page: Pick<ProjectManualPageProps, 'manual' | 'loading' | 'failed' | 'onRefresh' | 'refreshBusy' | 'refreshStatus'> = {
        manual: query.data,
        loading: query.isLoading,
        failed: query.isError || (project !== '' && query.data === null),
        onRefresh: query.data?.can_refresh && team ? () => refresh.mutate({ team, project }) : undefined,
        refreshBusy: localRefresh && refresh.isPending,
        refreshStatus: localRefresh && refresh.isError ? 'error'
            : refreshRequested ? (query.data?.needs_refresh === false ? 'finished' : 'queued')
            : localRefresh && refresh.data === 'current' ? 'current' : undefined,
    };

    return { query, page };
}
