import { api } from '../../lib/api';
import type { KbTreeMode, KbTreeResponse } from '../admin/admin.api';

export interface ProjectManual {
    status: 'ready' | 'updating' | 'empty' | 'not_enabled';
    updated_at: string | null;
    can_refresh?: boolean;
    needs_refresh?: boolean;
    sections: Array<{
        key: 'overview' | 'procedures' | 'decisions' | 'metrics' | 'recent';
        entries: Array<{
            id: string;
            document_id: number;
            chunk_id: number;
            title: string;
            heading: string;
            text: string;
            imported_at: string | null;
        }>;
    }>;
}

/**
 * Reader-side KB tree.
 *
 * Deliberately NOT the admin `/api/admin/kb/tree`: that route is gated
 * `role:admin|super-admin`, so a viewer or editor would get a 403. Both
 * endpoints are served by the same `KbTreeService` and return the same
 * envelope, which is why the admin `KbTreeResponse` type is reused
 * verbatim rather than cloned.
 *
 * There is no `with_trashed` parameter by design: the reader endpoint
 * never returns soft-deleted documents (R2).
 */
export const kbBrowseApi = {
    async manual(project: string): Promise<ProjectManual | null> {
        const { data, status } = await api.get<ProjectManual>(`/api/kb/projects/${encodeURIComponent(project)}/wiki/home`, {
            validateStatus: (status) => status === 200 || status === 404,
        });
        return status === 404 ? null : data;
    },

    async refreshManual(project: string): Promise<'queued' | 'current'> {
        const { data } = await api.post<{ status: 'queued' | 'current' }>(`/api/admin/kb/projects/${encodeURIComponent(project)}/wiki/home/refresh`);
        return data.status;
    },

    async tree(project: string | null, mode: KbTreeMode, ingestedFrom = '', ingestedTo = ''): Promise<KbTreeResponse> {
        const { data } = await api.get<KbTreeResponse>('/api/kb/tree', {
            params: {
                ...(project !== null && project !== '' ? { project } : {}),
                mode,
                ingested_from: ingestedFrom || undefined,
                ingested_to: ingestedTo || undefined,
            },
        });
        return data;
    },
};
