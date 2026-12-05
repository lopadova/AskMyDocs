import { useEffect, useRef, useState, type FormEvent, type ReactNode, type RefCallback } from 'react';
import { Button } from '../../../components/Button';
import { Badge } from '../../../components/ui/badge';
import { Card, CardContent, CardFooter } from '../../../components/ui/card';
import { FormField, type FormFieldControlProps } from '../../../components/ui/form-field';
import { Input } from '../../../components/ui/input';
import { SelectField, SelectOption } from '../../../components/ui/select-field';
import { useUiTranslation } from '../../../lib/ui-locale';
import { changeRuntimeSetting, type RuntimeSetting, type SettingAction, type SettingValue } from './runtime-settings.api';
import { PROVIDER_NAMES, RESULT_LABELS, RUNTIME_FIELDS, SOURCE_LABELS } from './runtime-settings-copy';
import { SettingHelp } from './SettingHelp';

type ConfirmationAction = 'import' | 'clear';

export function RuntimeSettingForm({ settingKey, field, disabled, refresh, card }: {
    settingKey: string;
    field: RuntimeSetting;
    disabled: boolean;
    refresh: () => Promise<void>;
    card?: { id: string; labelledBy: string; header: ReactNode };
}) {
    const { t, locale } = useUiTranslation();
    const [busy, setBusy] = useState<SettingAction | null>(null);
    const [notice, setNotice] = useState<{ result: keyof typeof RESULT_LABELS; action: SettingAction } | null>(null);
    const [confirm, setConfirm] = useState<{ action: ConfirmationAction; revision: string } | null>(null);
    const control = useRef<HTMLInputElement | HTMLButtonElement>(null);
    const importButton = useRef<HTMLButtonElement>(null);
    const clearButton = useRef<HTMLButtonElement>(null);
    const returnToAction = useRef<ConfirmationAction | null>(null);
    const copy = RUNTIME_FIELDS[settingKey];
    const secret = field.type === 'secret';
    const invalid = notice?.action === 'set' && notice.result === 'invalid';
    const locked = disabled || busy !== null;

    useEffect(() => {
        if (confirm || locked) return;
        if (returnToAction.current) {
            const origin = returnToAction.current === 'import' ? importButton.current : clearButton.current;
            (origin ?? control.current)?.focus();
            returnToAction.current = null;
        } else if (invalid) {
            control.current?.focus();
        }
    }, [confirm, invalid, locked]);

    function display(value: SettingValue | undefined) {
        if (value === null || value === undefined) return t('Absent');
        if (typeof value === 'boolean') return t(value ? 'Enabled' : 'Disabled');
        if (typeof value === 'number') return new Intl.NumberFormat(locale, { maximumFractionDigits: 8 }).format(value);
        return value === '' ? t('Empty text') : (field.type === 'enum' ? PROVIDER_NAMES[value] ?? value : value);
    }

    async function apply(action: SettingAction, revision = field.revision, value?: SettingValue) {
        if (locked) return;
        setBusy(action);
        setNotice(null);
        const result = await changeRuntimeSetting(settingKey, action, revision, value);
        if (result === 'ok' || result === 'conflict') await refresh();
        setNotice({ action, result });
        setConfirm(null);
        setBusy(null);
    }

    function showInvalidInput() {
        setNotice({ action: 'set', result: 'invalid' });
        control.current?.focus();
    }

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (locked || confirm) return;
        const value = new FormData(event.currentTarget).get('runtimeValue');
        if (typeof value !== 'string') return;
        if ((field.type === 'enum' && !field.options?.includes(value)) ||
            (field.type === 'bool' && value !== 'true' && value !== 'false')) {
            showInvalidInput();
            return;
        }
        if (secret) event.currentTarget.reset();
        const parsed = field.type === 'bool' ? value === 'true'
            : field.type === 'int' || field.type === 'decimal' ? Number(value) : value;
        void apply('set', field.revision, parsed);
    }

    function confirmAction(action: ConfirmationAction, revision: string) {
        returnToAction.current = action;
        setConfirm({ action, revision });
    }

    const content = <>
        <FormField label={t(copy.label)} help={t(copy.hint)} required={field.type !== 'text'}
            error={invalid ? t(RESULT_LABELS.invalid) : undefined}
            labelAction={<SettingHelp label={t('About {field}', { field: t(copy.label) })}>
                <p>{t(copy.detail)}</p>
                <p>{t('Shipped default · {value}', { value: t(copy.defaultValue) })}</p>
                {field.min !== undefined && field.max !== undefined
                    && <p>{t('Accepted range · {min} to {max}', { min: field.min, max: field.max })}</p>}
                <p>{t('Applies to subsequent requests and jobs without a restart.')}</p>
            </SettingHelp>}
            status={<div className="runtime-status">
                <Badge variant="outline" className="runtime-source">{t(SOURCE_LABELS[field.source])}</Badge>{' '}
                {secret ? <span>{t(field.source === 'absent' ? 'No key configured' : 'Key configured')}</span>
                    : <span className="runtime-effective">{t('Effective · {value}', { value: display(field.value) })}</span>}
                {field.source === 'db' && (secret || field.value !== field.fallback)
                    && <> <span>{t('Fallback · {source}', { source: t(SOURCE_LABELS[field.fallback_source]) })}
                        {!secret && <> · {display(field.fallback)}</>}
                    </span></>}
            </div>}>
            {(props) => <RuntimeInput key={secret ? field.revision : JSON.stringify([field.revision, field.value])}
                control={props} field={field} disabled={locked} inputRef={(input) => { control.current = input; }} />}
        </FormField>
        {notice && !invalid && <p className="runtime-notice" role={notice.result === 'ok' ? 'status' : 'alert'}>
            {t(RESULT_LABELS[notice.result])}
        </p>}
    </>;

    const footer = <CardFooter align="end" className={card ? undefined : 'runtime-field-footer'}>
        {confirm ? <fieldset className="runtime-confirm">
            <legend>{t(confirm.action === 'import' ? 'Replace the database override?' : 'Remove the database override?')}</legend>
            <div className="runtime-confirm-actions">
                <Button variant="quiet" disabled={locked} onClick={() => setConfirm(null)}>{t('Cancel')}</Button>
                <Button variant="primary" autoFocus busy={busy === confirm.action} disabled={locked}
                    onClick={() => void apply(confirm.action, confirm.revision)}>{t('Confirm')}</Button>
            </div>
        </fieldset> : <>
            {field.can_import && <Button ref={importButton} variant="quiet" busy={busy === 'import'} disabled={locked}
                onClick={() => field.revision === null ? void apply('import') : confirmAction('import', field.revision)}>
                {t('Import into database')}
            </Button>}
            {field.revision !== null && <Button ref={clearButton} variant="quiet" busy={busy === 'clear'} disabled={locked}
                onClick={() => { if (field.revision !== null) confirmAction('clear', field.revision); }}>
                {t(field.fallback_source === 'env' ? 'Return to environment value' : 'Remove override')}
            </Button>}
            <Button variant="primary" type="submit" busy={busy === 'set'} disabled={locked}>{t('Save')}</Button>
        </>}
    </CardFooter>;

    return <form className={card ? undefined : 'runtime-setting-form'} aria-label={t(copy.label)}
        onSubmit={submit} onInvalid={(event) => {
            event.preventDefault();
            showInvalidInput();
        }}>
        {card ? <Card variant="settings" id={card.id} role="region" aria-labelledby={card.labelledBy}>
            {card.header}
            <CardContent className="runtime-card-content">{content}</CardContent>
            {footer}
        </Card> : <>{content}{footer}</>}
    </form>;
}

function RuntimeInput({ control, field, disabled, inputRef }: {
    control: FormFieldControlProps;
    field: RuntimeSetting;
    disabled: boolean;
    inputRef: RefCallback<HTMLInputElement | HTMLButtonElement>;
}) {
    const { t } = useUiTranslation();
    const common = { ...control, name: 'runtimeValue', disabled, ref: inputRef };
    if (field.type === 'bool' || field.type === 'enum') {
        const options = field.type === 'bool' ? ['true', 'false'] : field.options ?? [];
        const current = String(field.value ?? '');
        return <SelectField {...common} defaultValue={options.includes(current) ? current : ''}>
            {field.type === 'enum' && !options.includes(current) && <SelectOption value="" disabled>{t('Choose a provider')}</SelectOption>}
            {options.map((value) => <SelectOption key={value} value={value}>
                {field.type === 'bool' ? t(value === 'true' ? 'Enabled' : 'Disabled') : PROVIDER_NAMES[value] ?? value}
            </SelectOption>)}
        </SelectField>;
    }
    const numeric = field.type === 'int' || field.type === 'decimal';
    const secret = field.type === 'secret';
    return <Input {...common} type={secret ? 'password' : numeric ? 'number' : 'text'}
        dir={secret || numeric || field.type === 'model' || field.type === 'timezone' ? 'ltr' : undefined}
        defaultValue={secret ? '' : String(field.value ?? '')} autoComplete={secret ? 'new-password' : 'off'}
        spellCheck={false} min={numeric ? field.min : undefined} max={numeric ? field.max : undefined}
        maxLength={numeric ? undefined : field.max} step={numeric ? (field.type === 'int' ? 1 : 'any') : undefined} />;
}
