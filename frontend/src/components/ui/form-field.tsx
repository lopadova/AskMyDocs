import { useId, type ReactNode } from 'react';
import { Label } from './label';
import './form-field.css';

type FieldControlProps = {
    id: string;
    required?: boolean;
    'aria-describedby'?: string;
    'aria-invalid'?: true;
};

type FormFieldProps = {
    label: string;
    help?: string;
    error?: string;
    required?: boolean;
    children: (control: FieldControlProps) => ReactNode;
};

/** Binds a visible label, persistent help and validation feedback to one control. */
export function FormField({ label, help, error, required, children }: FormFieldProps) {
    const id = useId();
    const describedBy = [help && `${id}-help`, error && `${id}-error`].filter(Boolean).join(' ');

    return <div className="form-field">
        <Label htmlFor={id}>{label}</Label>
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
