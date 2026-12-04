import { useQuery } from '@tanstack/react-query';
import { LockKeyhole } from 'lucide-react';
import { Button } from '../../../components/Button';
import { useUiTranslation } from '../../../lib/ui-locale';
import { listDeploymentSettings } from './runtime-settings.api';
import { DEPLOYMENT_GROUPS, DEPLOYMENT_SOURCES, DEPLOYMENT_STATES, EMBEDDING_SELECTION } from './deployment-settings-copy';
import { PROVIDER_NAMES } from './runtime-settings-copy';
import { SettingHelp } from './SettingHelp';

export function DeploymentSettingsCard() {
    const { t, locale } = useUiTranslation();
    const query = useQuery({ queryKey: ['platform-deployment-settings'], queryFn: listDeploymentSettings, retry: false });
    const data = query.data;

    return <section id="deploy-settings" className="runtime-card runtime-deploy" aria-labelledby="deploy-settings-title">
        <header className="runtime-card-heading">
            <span className="runtime-card-icon"><LockKeyhole size={19} aria-hidden /></span>
            <div>
                <div className="runtime-card-title">
                    <h2 id="deploy-settings-title">{t('Managed by deployment')}</h2>
                    <span className="runtime-source">{t('Read only')}</span>
                </div>
                <p>{t('Review values that affect stored documents and search indexes. Changes require a coordinated deploy.')}</p>
            </div>
        </header>
        {query.isLoading && <p className="runtime-feedback" role="status">{t('Loading deployment settings…')}</p>}
        {query.isError && <p className="runtime-feedback" role="alert">{t('Could not load deployment settings.')}{' '}
            <Button size="sm" onClick={() => void query.refetch()}>{t('Retry')}</Button>
        </p>}
        {data && DEPLOYMENT_GROUPS.map((group) => <section key={group.title} className="runtime-subgroup">
            <h3>{t(group.title)}</h3>
            <dl className="runtime-fields runtime-diagnostics">
                {group.fields.map((copy) => {
                    const field = data[copy.key];
                    if (!field) return null;
                    const value = typeof field.value === 'number' ? new Intl.NumberFormat(locale).format(field.value)
                        : field.value === null ? t(DEPLOYMENT_STATES[field.state]) : PROVIDER_NAMES[field.value] ?? field.value;
                    return <div key={copy.key} className="runtime-field">
                        <dt className="runtime-field-title">
                            <span>{t(copy.label)}</span>
                            <SettingHelp label={t('About {field}', { field: t(copy.label) })}>
                                <p>{'plan' in copy ? t(copy.change, { plan: t(copy.plan) }) : t(copy.change)}</p>
                            </SettingHelp>
                        </dt>
                        <dd className="runtime-diagnostic-value">
                            <bdi>{value}</bdi>
                            <span className="runtime-source">{t(DEPLOYMENT_SOURCES[field.source])}</span>
                        </dd>
                        {field.selection && <dd className="runtime-hint">{t(EMBEDDING_SELECTION[field.selection])}</dd>}
                        <dd className="runtime-hint">{t(copy.reason)}</dd>
                    </div>;
                })}
            </dl>
        </section>)}
    </section>;
}
