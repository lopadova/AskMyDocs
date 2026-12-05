import { useQuery } from '@tanstack/react-query';
import { BookOpen, Cpu, MessageSquare } from 'lucide-react';
import { Button } from '../../../components/Button';
import { Card, CardContent, CardDescription, CardHeader, CardIcon, CardTitle } from '../../../components/ui/card';
import { useUiTranslation } from '../../../lib/ui-locale';
import { RuntimeSettingsGuide } from '../../platform-assistant/RuntimeSettingsGuide';
import { DeploymentSettingsCard } from './DeploymentSettingsCard';
import { RuntimeSettingForm } from './RuntimeSettingForm';
import { KB_GROUPS, PROVIDER_CARDS } from './runtime-settings-copy';
import { listRuntimeSettings } from './runtime-settings.api';
import './runtime-settings.css';

export function RuntimeSettingsView() {
    const { t } = useUiTranslation();
    const query = useQuery({ queryKey: ['platform-runtime-settings'], queryFn: listRuntimeSettings, retry: false });
    const data = query.data;
    const catalog = data?.fields ?? {};
    const defaultChat = catalog['ai.default'];
    const providers = PROVIDER_CARDS.filter(({ fields }) => fields.some((key) => catalog[key]));
    const knowledgeGroups = KB_GROUPS.filter(({ fields }) => fields.some((key) => catalog[key]));
    const refresh = async () => { await query.refetch(); };
    const disabled = !data?.available;

    function forms(keys: string[]) {
        return <div className="runtime-fields">
            {keys.map((key) => catalog[key] && <RuntimeSettingForm key={key}
                settingKey={key} field={catalog[key]} disabled={disabled} refresh={refresh} />)}
        </div>;
    }

    return <div className="runtime-settings">
        <header className="runtime-heading">
            <h1>{t('Platform runtime settings')}</h1>
        </header>
        <RuntimeSettingsGuide />
        <nav aria-label={t('Settings sections')} className="runtime-index">
            {defaultChat && <a href="#default-chat">{t('Default chat')}</a>}
            {providers.length > 0 && <a href="#ai-providers">{t('AI providers')}</a>}
            {knowledgeGroups.length > 0 && <a href="#knowledge-base">{t('Knowledge Base settings')}</a>}
            <a href="#deploy-settings">{t('Managed by deployment')}</a>
        </nav>

        {query.isLoading && <p role="status">{t('Loading settings…')}</p>}
        {query.isError && <p className="runtime-feedback" role="alert">{t('Could not load settings.')}{' '}
            <Button size="sm" onClick={() => void refresh()}>{t('Retry')}</Button>
        </p>}
        {data && disabled && <p className="runtime-feedback" role="alert">{t('Runtime storage is unavailable.')}</p>}

        {defaultChat && <RuntimeSettingForm settingKey="ai.default" field={defaultChat} disabled={disabled} refresh={refresh}
            card={{
                id: 'default-chat',
                labelledBy: 'default-chat-title',
                header: <CardHeader>
                    <CardIcon><MessageSquare size={19} /></CardIcon>
                    <CardTitle><h2 id="default-chat-title">{t('Default chat')}</h2></CardTitle>
                    <CardDescription>{t('Choose the platform fallback for chat requests.')}</CardDescription>
                </CardHeader>,
            }} />}

        {providers.length > 0 && <section id="ai-providers" className="runtime-domain" aria-labelledby="ai-providers-title">
            <h2 id="ai-providers-title">{t('AI providers')}</h2>
            <div className="runtime-provider-list">
                {providers.map(({ id, title, fields }) => <Card key={id} variant="settings" role="region" aria-labelledby={id}>
                    <CardHeader>
                        <CardIcon><Cpu size={19} /></CardIcon>
                        <CardTitle><h3 id={id}>{title}</h3></CardTitle>
                        <CardDescription>{t(id === 'openrouter'
                            ? 'Set the default model, credential and application attribution.'
                            : 'Set the default text model and manage the provider credential.')}</CardDescription>
                    </CardHeader>
                    <CardContent>{forms(fields)}</CardContent>
                </Card>)}
            </div>
        </section>}

        {knowledgeGroups.length > 0 && <Card id="knowledge-base" variant="settings" role="region" aria-labelledby="knowledge-base-title">
            <CardHeader>
                <CardIcon><BookOpen size={19} /></CardIcon>
                <CardTitle><h2 id="knowledge-base-title">{t('Knowledge Base settings')}</h2></CardTitle>
                <CardDescription>{t('Tune Markdown ingestion, embedding reuse, and retrieval.')}</CardDescription>
            </CardHeader>
            <CardContent className="runtime-card-content">
                {knowledgeGroups.map(({ id, title, fields }) => <section key={id} className="runtime-subgroup" aria-labelledby={id}>
                    <h3 id={id}>{t(title)}</h3>
                    {forms(fields)}
                </section>)}
            </CardContent>
        </Card>}

        <DeploymentSettingsCard />
    </div>;
}
