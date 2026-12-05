import { useQuery } from '@tanstack/react-query';
import { LockKeyhole } from 'lucide-react';
import { Button } from '../../../components/Button';
import { Badge } from '../../../components/ui/badge';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardIcon, CardTitle } from '../../../components/ui/card';
import { useUiTranslation } from '../../../lib/ui-locale';
import { listDeploymentSettings } from './runtime-settings.api';
import { DEPLOYMENT_GROUPS, DEPLOYMENT_SOURCES, DEPLOYMENT_STATES, EMBEDDING_SELECTION } from './deployment-settings-copy';
import { PROVIDER_NAMES } from './runtime-settings-copy';
import { SettingHelp } from './SettingHelp';

export function DeploymentSettingsCard() {
    const { t, locale } = useUiTranslation();
    const query = useQuery({ queryKey: ['platform-deployment-settings'], queryFn: listDeploymentSettings, retry: false });
    const data = query.data;

    return <Card variant="settings" id="deploy-settings" role="region" aria-labelledby="deploy-settings-title">
        <CardHeader>
            <CardIcon><LockKeyhole size={19} /></CardIcon>
            <CardTitle><h2 id="deploy-settings-title">{t('Managed by deployment')}</h2></CardTitle>
            <CardDescription>{t('Review values that affect stored documents and search indexes. Changes require a coordinated deploy.')}</CardDescription>
        </CardHeader>
        <CardContent className="runtime-card-content">
            <Badge variant="outline" className="runtime-source">{t('Read only')}</Badge>
            {query.isLoading && <p className="runtime-feedback" role="status">{t('Loading deployment settings…')}</p>}
            {query.isError && <p className="runtime-feedback" role="alert">{t('Could not load deployment settings.')}{' '}
                <Button size="sm" onClick={() => void query.refetch()}>{t('Retry')}</Button>
            </p>}
            {data && DEPLOYMENT_GROUPS.map((group) => {
                const fields = group.fields.filter(({ key }) => data[key]);
                if (!fields.length) return null;
                return <section key={group.title} className="runtime-subgroup">
                    <h3>{t(group.title)}</h3>
                    <dl className="runtime-fields runtime-diagnostics">
                        {fields.map((copy) => {
                            const field = data[copy.key];
                            const value = typeof field.value === 'number' ? new Intl.NumberFormat(locale).format(field.value)
                                : field.value === null ? t(DEPLOYMENT_STATES[field.state]) : PROVIDER_NAMES[field.value] ?? field.value;
                            return <div key={copy.key} className="runtime-diagnostic">
                                <dt className="runtime-field-title">
                                    <span>{t(copy.label)}</span>
                                    <SettingHelp label={t('About {field}', { field: t(copy.label) })}>
                                        <p>{'plan' in copy ? t(copy.change, { plan: t(copy.plan) }) : t(copy.change)}</p>
                                    </SettingHelp>
                                </dt>
                                <dd className="runtime-diagnostic-value">
                                    <bdi>{value}</bdi>
                                    <Badge variant="outline" className="runtime-source">{t(DEPLOYMENT_SOURCES[field.source])}</Badge>
                                </dd>
                                {field.selection && <dd className="runtime-hint">{t(EMBEDDING_SELECTION[field.selection])}</dd>}
                                <dd className="runtime-hint">{t(copy.reason)}</dd>
                            </div>;
                        })}
                    </dl>
                </section>;
            })}
        </CardContent>
        <CardFooter align="end">
            <a className="runtime-guide-link" href="#guide-managed-deploy">{t('Read the deployment guide')}</a>
        </CardFooter>
    </Card>;
}
