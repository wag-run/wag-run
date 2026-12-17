import { useId } from 'react';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { FluxDescription, FluxError, FluxField, FluxLabel, fluxInputClasses, fluxSelectClasses, fluxTextareaClasses } from './flux-field';
import { JsonEditor } from './json-editor';

/**
 * App\Enums\ValueType's values.
 */
export type StoreValueType = 'string' | 'number' | 'boolean' | 'object' | 'array' | 'datetime';

export interface StoreValueInputProps {
    /** The type of the data store entry the value is for. */
    type: StoreValueType;
    /** The value as text, which the store converts. */
    value: string;
    onChange: (value: string) => void;
    label: string;
    /** A validation message. */
    error?: string | null;
}

/**
 * The input for a data store value of a type, as text the store converts:
 * a true/false select, a number or date input, a textarea for text, or the
 * JSON editor for an object or array. partials/store-value-input. Reads
 * workspaces.data_store.* strings, so the page must share the workspaces
 * lang group.
 */
export function StoreValueInput({ type, value, onChange, label, error = null }: StoreValueInputProps) {
    const __ = useTrans();
    const id = useId();
    const invalid = !! error;
    const invalidAttributes = invalid ? { 'aria-invalid': true, 'data-invalid': '' } : {};

    if (type === 'object' || type === 'array') {
        return (
            <JsonEditor
                value={value}
                onChange={onChange}
                rows={5}
                label={label}
                placeholder={type === 'object' ? '{}' : '[]'}
                description={__('workspaces.data_store.json_help')}
                error={error}
            />
        );
    }

    return (
        <FluxField>
            <FluxLabel htmlFor={id}>{label}</FluxLabel>
            {type === 'datetime' ? <FluxDescription>{__('workspaces.data_store.datetime_help')}</FluxDescription> : null}
            {type === 'boolean' ? (
                <select id={id} className={fluxSelectClasses(invalid)} value={value} onChange={(event) => onChange(event.target.value)} data-flux-control="" data-flux-select-native="" {...invalidAttributes}>
                    <option value="false">false</option>
                    <option value="true">true</option>
                </select>
            ) : type === 'string' ? (
                <textarea id={id} rows={3} className={fluxTextareaClasses} value={value} onChange={(event) => onChange(event.target.value)} data-flux-control="" {...invalidAttributes} />
            ) : (
                <div data-flux-input className="group/input relative block w-full">
                    <input
                        id={id}
                        type="text"
                        className={cn(fluxInputClasses(), 'font-mono')}
                        inputMode={type === 'number' ? 'decimal' : undefined}
                        placeholder={type === 'number' ? '0' : '2026-01-31T09:00:00Z'}
                        value={value}
                        onChange={(event) => onChange(event.target.value)}
                        data-flux-control=""
                        {...invalidAttributes}
                    />
                </div>
            )}
            <FluxError message={error} />
        </FluxField>
    );
}
