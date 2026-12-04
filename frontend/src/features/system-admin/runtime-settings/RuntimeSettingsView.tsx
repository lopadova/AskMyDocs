import { useId, useState, type FormEvent } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Info } from 'lucide-react';
import { Button } from '../../../components/Button';
import { useUiTranslation } from '../../../lib/ui-locale';
import {
    changeRuntimeSetting, listRuntimeSettings, type RuntimeSetting, type SettingAction, type SettingValue,
} from './runtime-settings.api';
import { PROVIDER_NAMES, RESULT_LABELS, RUNTIME_FIELDS, RUNTIME_GROUPS, SOURCE_LABELS } from './runtime-settings-copy';
import './runtime-settings.css';

export function RuntimeSettingsView() {
    const { t } = useUiTranslation();
    const query = useQuery({ queryKey: ['platform-runtime-settings'], queryFn: listRuntimeSettings, retry: false });
    const data = query.data;

    return <div className="runtime-settings">
        <header className="runtime-heading">
            <h1>{t('Platform runtime settings')}</h1>
            <p>{t('Manage shared defaults for AI providers and the Knowledge Base.')}</p>
        </header>
        {query.isLoading && <p role="status">{t('Loading settings…')}</p>}
        {query.isError && <p role="alert">{t('Could not load settings.')}{' '}
            <Button size="sm" onClick={() => void query.refetch()}>{t('Retry')}</Button>
        </p>}
        {data && <>
            {!data.available && <p role="alert">{t('Runtime storage is unavailable.')}</p>}
            <nav aria-label={t('Settings sections')} className="runtime-index">
                {RUNTIME_GROUPS.map((group) => <a key={group.id} href={`#${group.id}`}>{t(group.title)}</a>)}
            </nav>
            {RUNTIME_GROUPS.map((group) => <section key={group.id} className="runtime-domain" aria-labelledby={group.id}>
                <header>
                    <h2 id={group.id}>{t(group.title)}</h2>
                    <p>{t(group.intro)}</p>
                </header>
                <div className="runtime-grid">
                    {group.sections.map((section) => <section key={section.id} className="runtime-card" aria-labelledby={section.id}>
                        <h3 id={section.id}>{t(section.title)}</h3>
                        {section.fields.map((id) => data.fields[id] && <RuntimeField key={id}
                            settingKey={id} field={data.fields[id]} disabled={!data.available}
                            refresh={async () => { await query.refetch(); }} />)}
                    </section>)}
                </div>
            </section>)}
        </>}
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
            <FieldHelp label={t('About {field}', { field: t(copy.label) })}>
                <p>{t(copy.detail)}</p>
                <p>{t('Shipped default · {value}', { value: t(copy.defaultValue) })}</p>
                {field.min !== undefined && field.max !== undefined
                    && <p>{t('Accepted range · {min} to {max}', { min: field.min, max: field.max })}</p>}
                <p>{t('Applies to subsequent requests and jobs without a restart.')}</p>
            </FieldHelp>
        </div>
        <p id={`${id}-hint`} className="runtime-hint">{t(copy.hint)}</p>
        <div id={`${id}-source`} className="runtime-status">
            <span className="runtime-source">{t(SOURCE_LABELS[field.source])}</span>
            {!secret && <span>{t('Effective · {value}', { value: display(field.value) })}</span>}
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

function FieldHelp({ label, children }: { label: string; children: React.ReactNode }) {
    const id = useId();
    const [hovered, setHovered] = useState(false);
    const [expanded, setExpanded] = useState(false);
    const open = expanded || hovered;
    return <div className="runtime-info"
        onPointerEnter={(event) => { if (event.pointerType === 'mouse') setHovered(true); }}
        onPointerLeave={() => setHovered(false)}
        onBlur={(event) => { if (!event.currentTarget.contains(event.relatedTarget)) setExpanded(false); }}
        onKeyDown={(event) => {
            if (event.key === 'Escape') { setExpanded(false); setHovered(false); }
        }}>
        <Button size="sm" variant="quiet" iconOnly aria-label={label} aria-controls={id} aria-expanded={open}
            onClick={() => { setExpanded(!expanded); setHovered(false); }}>
            <Info size={15} aria-hidden />
        </Button>
        <div className="runtime-info-panel" id={id} hidden={!open}>{children}</div>
    </div>;
}
