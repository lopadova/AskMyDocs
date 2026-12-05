import guides from '../../../../resources/assistant/platform-guides.json';

export type GuideId = keyof typeof guides;
export const PLATFORM_GUIDES = guides;

export const PAGE_GUIDES: Readonly<Record<string, GuideId>> = {
    '/app/system/runtime-settings': 'runtime-settings',
    '/app/system/tenants': 'tenants',
    '/app/system/super-admins': 'super-admins',
};
