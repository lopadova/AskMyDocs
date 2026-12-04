import { useId, useState, type FormEvent } from 'react';
import { useQuery } from '@tanstack/react-query';
import { BookOpen, Cpu, MessageSquare } from 'lucide-react';
import { Button } from '../../../components/Button';
import { useUiTranslation } from '../../../lib/ui-locale';
import {
    changeRuntimeSetting, listRuntimeSettings, type RuntimeSetting, type SettingAction, type SettingValue,
} from './runtime-settings.api';
import { KB_GROUPS, PROVIDER_CARDS, PROVIDER_NAMES, RESULT_LABELS, RUNTIME_FIELDS, SOURCE_LABELS } from './runtime-settings-copy';
import { DeploymentSettingsCard } from './DeploymentSettingsCard';
import { SettingHelp } from './SettingHelp';
import './runtime-settings.css';

export function RuntimeSettingsView() {
    const { t } = useUiTranslation();
    const query = useQuery({ queryKey: ['platform-runtime-settings'], queryFn: listRuntimeSettings, retry: false });
    const data = query.data;

    function fields(keys: string[]) {
        return <div className="runtime-fields">
            {keys.map((key) => data?.fields[key] && <RuntimeField key={key}
                settingKey={key} field={data.fields[key]} disabled={!data.available}
                refresh={async () => { await query.refetch(); }} />)}
        </div>;
    }

    return <div className="runtime-settings">
        <header className="runtime-heading">
            <h1>{t('Platform runtime settings')}</h1>
            <p>{t('Set platform defaults for chat and the Knowledge Base, and check deployment-managed settings.')}</p>
        </header>
        <nav aria-label={t('Settings sections')} className="runtime-index">
            {data && <>
                <a href="#default-chat">{t('Default chat')}</a>
                <a href="#ai-providers">{t('AI providers')}</a>
                <a href="#knowledge-base">{t('Knowledge Base settings')}</a>
            </>}
            <a href="#deploy-settings">{t('Managed by deployment')}</a>
        </nav>

        {query.isLoading && <p role="status">{t('Loading settings…')}</p>}
        {query.isError && <p className="runtime-feedback" role="alert">{t('Could not load settings.')}{' '}
            <Button size="sm" onClick={() => void query.refetch()}>{t('Retry')}</Button>
        </p>}
        {data && <>
            {!data.available && <p className="runtime-feedback" role="alert">{t('Runtime storage is unavailable.')}</p>}
            <section id="default-chat" className="runtime-card runtime-chat-default" aria-labelledby="default-chat-title">
                <header className="runtime-card-heading">
                    <span className="runtime-card-icon"><MessageSquare size={19} aria-hidden /></span>
                    <h2 id="default-chat-title">{t('Default chat')}</h2>
                </header>
                {fields(['ai.default'])}
            </section>

            <section id="ai-providers" className="runtime-domain" aria-labelledby="ai-providers-title">
                <header className="runtime-domain-heading">
                    <h2 id="ai-providers-title">{t('AI providers')}</h2>
                    <p>{t('Set each provider’s text model and manage its write-only credential.')}</p>
                </header>
                <div className="runtime-provider-list">
                    {PROVIDER_CARDS.map(({ id, title, fields: keys }) => <section key={id} className="runtime-card" aria-labelledby={id}>
                        <header className="runtime-card-heading">
                            <span className="runtime-card-icon"><Cpu size={19} aria-hidden /></span>
                            <h3 id={id}>{title}</h3>
                        </header>
                        {fields(keys)}
                    </section>)}
                </div>
            </section>

            <section id="knowledge-base" className="runtime-card" aria-labelledby="knowledge-base-title">
                <header className="runtime-card-heading">
                    <span className="runtime-card-icon"><BookOpen size={19} aria-hidden /></span>
                    <div><h2 id="knowledge-base-title">{t('Knowledge Base settings')}</h2>
                        <p>{t('Tune Markdown ingestion, embedding reuse, and retrieval.')}</p>
                    </div>
                </header>
                {KB_GROUPS.map(({ id, title, fields: keys }) => <section key={id} className="runtime-subgroup" aria-labelledby={id}>
                    <h3 id={id}>{t(title)}</h3>
                    {fields(keys)}
                </section>)}
            </section>
        </>}
        <DeploymentSettingsCard />
    </div>;
}

function RuntimeField({ settingKey, field, disabled, refresh }: {
    settingKey: string;
    field: RuntimeSetting;
    disabled: boolean;
    refresh: () => Promise<void>;
}) {
    const { t, locale } = useUiTranslation();
    const id = useId();
    const [busy, setBusy] = useState<SettingAction | null>(null);
    const [notice, setNotice] = useState<keyof typeof RESULT_LABELS | null>(null);
    const [confirm, setConfirm] = useState<{ action: 'import' | 'clear'; revision: string } | null>(null);
    const copy = RUNTIME_FIELDS[settingKey];
    const secret = field.type === 'secret';
    const display = (value: SettingValue | undefined) => {
        if (value === null || value === undefined) return t('Absent');
        if (typeof value === 'boolean') return t(value ? 'Enabled' : 'Disabled');
        if (typeof value === 'number') return new Intl.NumberFormat(locale, { maximumFractionDigits: 8 }).format(value);
        return value === '' ? t('Empty text') : (field.type === 'enum' ? PROVIDER_NAMES[value] ?? value : value);
    };

    async function apply(action: SettingAction, revision = field.revision, value?: SettingValue) {
        setBusy(action);
        setNotice(null);
        const result = await changeRuntimeSetting(settingKey, action, revision, value);
        if (result === 'ok' || result === 'conflict') await refresh();
        setNotice(result);
        setConfirm(null);
        setBusy(null);
    }

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const value = new FormData(event.currentTarget).get('runtimeValue');
        if (typeof value !== 'string') return;
        if (secret) event.currentTarget.reset();
        const parsed = field.type === 'bool' ? value === 'true'
            : field.type === 'int' || field.type === 'decimal' ? Number(value) : value;
        void apply('set', field.revision, parsed);
    }

    function chooseImport() {
        if (field.revision) setConfirm({ action: 'import', revision: field.revision });
        else void apply('import');
    }

    return <form className="runtime-field" onSubmit={submit}>
        <div className="runtime-field-title">
            <label htmlFor={id}>{t(copy.label)}</label>
            <SettingHelp label={t('About {field}', { field: t(copy.label) })}>
                <p>{t(copy.detail)}</p>
                <p>{t('Shipped default · {value}', { value: t(copy.defaultValue) })}</p>
                {field.min !== undefined && field.max !== undefined
                    && <p>{t('Accepted range · {min} to {max}', { min: field.min, max: field.max })}</p>}
                <p>{t('Applies to subsequent requests and jobs without a restart.')}</p>
            </SettingHelp>
        </div>
        <p id={`${id}-hint`} className="runtime-hint">{t(copy.hint)}</p>
        <div id={`${id}-source`} className="runtime-status">
            <span className="runtime-source">{t(SOURCE_LABELS[field.source])}</span>
            {secret ? <span>{t(field.source === 'absent' ? 'No key configured' : 'Key configured')}</span>
                : <span className="runtime-effective">{t('Effective · {value}', { value: display(field.value) })}</span>}
            {field.source === 'db' && (secret || field.value !== field.fallback)
                && <span>{t('Fallback · {source}', { source: t(SOURCE_LABELS[field.fallback_source]) })}
                    {!secret && <> · {display(field.fallback)}</>}
                </span>}
        </div>
        <div className="runtime-control">
            <RuntimeInput key={`${field.revision}:${String(field.value)}`} id={id} field={field} disabled={disabled || busy !== null} />
            <Button size="sm" variant="primary" type="submit" busy={busy === 'set'}
                disabled={disabled || busy !== null || confirm !== null}>{t('Save')}</Button>
        </div>
        {(field.can_import || field.revision) && <div className="runtime-actions">
            {field.can_import && <Button size="sm" variant="quiet" onClick={chooseImport} busy={busy === 'import'}
                disabled={disabled || busy !== null || confirm !== null}>{t('Import into database')}</Button>}
            {field.revision && <Button size="sm" variant="quiet" busy={busy === 'clear'}
                onClick={() => setConfirm({ action: 'clear', revision: field.revision! })}
                disabled={disabled || busy !== null || confirm !== null}>
                {t(field.fallback_source === 'env' ? 'Return to environment value' : 'Remove override')}
            </Button>}
        </div>}
        {confirm && <fieldset className="runtime-confirm">
            <legend>{t(confirm.action === 'import' ? 'Replace the database override?' : 'Remove the database override?')}</legend>
            <Button size="sm" variant="primary" autoFocus disabled={busy !== null}
                onClick={() => void apply(confirm.action, confirm.revision)}>{t('Confirm')}</Button>
            <Button size="sm" variant="quiet" disabled={busy !== null} onClick={() => setConfirm(null)}>{t('Cancel')}</Button>
        </fieldset>}
        {notice && <p className="runtime-notice" role={notice === 'ok' ? 'status' : 'alert'}>{t(RESULT_LABELS[notice])}</p>}
    </form>;
}

function RuntimeInput({ id, field, disabled }: { id: string; field: RuntimeSetting; disabled: boolean }) {
    const { t } = useUiTranslation();
    const describedBy = `${id}-hint ${id}-source`;
    const common = { id, name: 'runtimeValue', disabled, 'aria-describedby': describedBy };
    if (field.type === 'bool' || field.type === 'enum') {
        const current = String(field.value ?? '');
        const valid = field.type === 'bool' || field.options?.includes(current);
        return <select {...common} required defaultValue={valid ? current : ''}>
            {field.type === 'bool' ? <>
                <option value="true">{t('Enabled')}</option><option value="false">{t('Disabled')}</option>
            </> : <>
                {!field.options?.includes(String(field.value)) && <option value="" disabled>{t('Choose a provider')}</option>}
                {field.options?.map((value) => <option key={value} value={value}>{PROVIDER_NAMES[value] ?? value}</option>)}
            </>}
        </select>;
    }
    const numeric = field.type === 'int' || field.type === 'decimal';
    const secret = field.type === 'secret';
    return <input {...common} type={secret ? 'password' : numeric ? 'number' : 'text'}
        dir={secret || numeric || field.type === 'model' || field.type === 'timezone' ? 'ltr' : undefined}
        defaultValue={secret ? '' : String(field.value ?? '')}
        required={field.type !== 'text'} autoComplete={secret ? 'new-password' : 'off'}
        spellCheck={false} min={numeric ? field.min : undefined} max={numeric ? field.max : undefined}
        maxLength={numeric ? undefined : field.max} step={numeric ? (field.type === 'int' ? 1 : 'any') : undefined} />;
}
