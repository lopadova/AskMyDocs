import { isAxiosError } from 'axios';
import { api, ensureCsrfCookie, resetCsrf } from '../../lib/api';
import type { GuideId } from './platform-guides';

export interface SidebarTurn {
    id: string;
    message: string;
    status: 'processing' | 'completed' | 'failed';
    available: boolean;
    answer: string | null;
    sources: { id: string; title: string; url: string }[];
}

export interface SidebarSession {
    session_id: string | null;
    turns: SidebarTurn[];
    next_cursor: number | null;
}

export interface SidebarSubmission {
    session_id: string | null;
    client_message_id: string;
    message: string;
}

const assistant = '/api/system-admin/assistant';
const session = assistant + '/session';

export async function listAssistantTurns(before?: number, signal?: AbortSignal): Promise<SidebarSession> {
    const { data } = await api.get<SidebarSession>(session, { params: { before }, signal });
    return data;
}

export async function submitAssistantTurn(guide: GuideId, input: SidebarSubmission): Promise<void> {
    await ensureCsrfCookie();
    const { data } = await api.get<{ token: string }>(`${assistant}/context/${guide}`);
    try {
        await api.post(session + '/turns', { ...input, context_token: data.token });
    } catch (error) {
        if (!isAxiosError(error) || error.response) throw error;

        // A dropped connection can still have submitted the turn.
        try {
            await api.get(`${session}/turns/${input.client_message_id}`);
        } catch {
            throw error;
        }
    }
}

export async function resetAssistantTurns(id: string): Promise<void> {
    await ensureCsrfCookie();
    await api.delete(`${session}/${id}`);
}

export function assistantError(error: unknown): 'session' | 'access' | 'rate' | 'failed' {
    if (isAxiosError(error)) {
        const status = error.response?.status;
        if (status === 419) resetCsrf();
        if (status === 409 || status === 419 || status === 422) return 'session';
        if (status === 401 || status === 403) return 'access';
        if (status === 429) return 'rate';
    }
    return 'failed';
}
