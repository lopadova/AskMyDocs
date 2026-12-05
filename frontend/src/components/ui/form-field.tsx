import { useId, type ReactNode } from 'react';
import { Label } from './label';
import './form-field.css';

export type FormFieldControlProps = {
    id: string;
    required?: boolean;
    'aria-describedby'?: string;
    'aria-invalid'?: true;
};

type FormFieldProps = {
    label: string;
    labelAction?: ReactNode;
    status?: ReactNode;
    help?: string;
    error?: string;
    required?: boolean;
    children: (control: FormFieldControlProps) => ReactNode;
};

/** Binds a visible label, persistent help and validation feedback to one control. */
export function FormField({ label, labelAction, status, help, error, required, children }: FormFieldProps) {
    const id = useId();
    const describedBy = [status && `${id}-status`, help && `${id}-help`, error && `${id}-error`].filter(Boolean).join(' ');
    const fieldLabel = <Label htmlFor={id}>{label}</Label>;

    return <div className="form-field">
        {labelAction ? <div className="form-field-heading">{fieldLabel}{labelAction}</div> : fieldLabel}
        {status && <div id={`${id}-status`}>{status}</div>}
        {children({
            id,
            required,
            'aria-describedby': describedBy || undefined,
            'aria-invalid': error ? true : undefined,
        })}
        {help && <p id={`${id}-help`} className="form-field-help">{help}</p>}
        {error && <p id={`${id}-error`} className="form-field-error" role="alert">{error}</p>}
    </div>;
}
