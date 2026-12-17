import { useId } from 'react';
import { Input } from '@/components/ui/input';
import { Select } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/lib/i18n';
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

    if (type === 'boolean') {
        return (
            <Select id={id} label={label} error={error} value={value} onChange={(event) => onChange(event.target.value)}>
                <option value="false">false</option>
                <option value="true">true</option>
            </Select>
        );
    }

    if (type === 'string') {
        return <Textarea id={id} rows={3} label={label} error={error} value={value} onChange={(event) => onChange(event.target.value)} />;
    }

    return (
        <Input
            id={id}
            type="text"
            label={label}
            description={type === 'datetime' ? __('workspaces.data_store.datetime_help') : undefined}
            error={error}
            inputClassName="font-mono"
            inputMode={type === 'number' ? 'decimal' : undefined}
            placeholder={type === 'number' ? '0' : '2026-01-31T09:00:00Z'}
            value={value}
            onChange={(event) => onChange(event.target.value)}
        />
    );
}
