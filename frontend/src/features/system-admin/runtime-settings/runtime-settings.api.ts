import { api, ensureCsrfCookie, resetCsrf } from '../../../lib/api';
import { isAxiosError } from 'axios';

export type SettingSource = 'db' | 'env' | 'default' | 'absent' | 'unknown';
export type SettingValue = string | number | boolean | null;
export type SettingAction = 'set' | 'import' | 'clear';

export interface RuntimeSetting {
    type: 'enum' | 'int' | 'decimal' | 'bool' | 'timezone' | 'model' | 'text' | 'secret';
    options?: string[];
    min?: number;
    max?: number;
    source: SettingSource;
    fallback_source: SettingSource;
    revision: string | null;
    can_import: boolean;
    value?: SettingValue;
    fallback?: SettingValue;
}

const url = '/api/system-admin/runtime-settings';

export async function listRuntimeSettings() {
    const { data } = await api.get<{ available: boolean; fields: Record<string, RuntimeSetting> }>(url);
    return data;
}

export async function changeRuntimeSetting(key: string, action: SettingAction, revision: string | null, value?: SettingValue) {
    try {
        await ensureCsrfCookie();
        await api.put(`${url}/${encodeURIComponent(key)}`, { action, revision, value, confirm_overwrite: action === 'import' && revision !== null });
        return 'ok';
    } catch (error) {
        if (isAxiosError(error)) {
            switch (error.response?.status) {
                case 409: return 'conflict';
                case 419: resetCsrf(); return 'expired';
                case 422: return error.response.data?.status === 'no_environment_value' ? 'no_environment_value' : 'invalid';
                case 503: return 'unavailable';
            }
        }
        // The Axios error can hold the request body. Only return a stable code.
        return 'failed';
    }
}

export type DeploymentSource = Exclude<SettingSource, 'db' | 'absent'> | 'config' | 'schema';

export interface DeploymentSetting {
    source: DeploymentSource;
    state: 'available' | 'unknown' | 'hidden' | 'none' | 'model_defined' | 'not_applicable';
    value: string | number | null;
    selection?: 'explicit' | 'inherited' | 'automatic';
}

export async function listDeploymentSettings() {
    const { data } = await api.get<{ fields: Record<string, DeploymentSetting> }>(`${url}/deploy`);
    return data.fields;
}
