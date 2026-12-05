import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createMemoryHistory, createRootRoute, createRoute, createRouter, RouterProvider } from '@tanstack/react-router';
import { render, screen } from '@testing-library/react';
import { chooseSelectOption } from '@/test-utils/select';
import userEvent from '@testing-library/user-event';
import { afterEach, expect, it, vi } from 'vitest';
import { useTeamStore } from '../../../lib/team-store';
import { kbBrowseApi } from '../../kb-browse/kb-browse.api';
import { adminKbApi } from '../admin.api';
import { ProjectManualView } from './ProjectManualView';

afterEach(() => vi.restoreAllMocks());

it('lets an administrator create the handbook from the dedicated Wiki page without an existing manual', async () => {
    useTeamStore.setState({ currentTeam: 'acme' });
    vi.spyOn(adminKbApi, 'projects').mockResolvedValue({ projects: ['operations', 'archive'] });
    const manual = vi.spyOn(kbBrowseApi, 'manual')
        .mockResolvedValueOnce({ status: 'not_enabled', updated_at: null, can_refresh: true, needs_refresh: true, sections: [] })
        .mockResolvedValue({ status: 'ready', updated_at: '2026-12-05T10:00:00Z', can_refresh: true, needs_refresh: false, sections: [] });
    const refresh = vi.spyOn(kbBrowseApi, 'refreshManual').mockResolvedValue('queued');
    const root = createRootRoute();
    const route = createRoute({
        getParentRoute: () => root,
        path: '/app/$teamHash/admin/kb/project-manual',
        validateSearch: (search) => ({ project: search.project as string | undefined, doc: search.doc as number | undefined }),
        component: ProjectManualView,
    });
    const router = createRouter({
        routeTree: root.addChildren([route]),
        history: createMemoryHistory({ initialEntries: ['/app/acme/admin/kb/project-manual'] }),
    });
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const user = userEvent.setup();
    render(<QueryClientProvider client={client}><RouterProvider router={router} /></QueryClientProvider>);

    expect(await screen.findByRole('heading', { name: 'Project handbook' })).toBeVisible();
    expect(manual).not.toHaveBeenCalled();
    await chooseSelectOption(await screen.findByRole('combobox', { name: 'Project' }), 'operations');
    const action = await screen.findByRole('button', { name: 'Create manual' });
    expect(action).toHaveAccessibleDescription('Uses indexed documents and makes the manual available to the project chat.');
    await user.click(action);

    expect(refresh).toHaveBeenCalledExactlyOnceWith('operations');
    expect(await screen.findByRole('button', { name: 'Update manual' })).toBeVisible();
    expect(router.state.location.search).toMatchObject({ project: 'operations' });
});
