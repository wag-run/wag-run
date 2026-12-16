import { Checkbox } from '@/components/ui/checkbox';
import { WithField } from '@/components/ui/field';
import { FileInput, Input } from '@/components/ui/input';
import { Select, SelectOption } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/lib/i18n';

/** A field as the Form trigger, the Manual trigger and the Task node declare it. */
export type FormFieldDefinition = {
    name: string;
    label?: string | null;
    type?: 'text' | 'textarea' | 'checkbox' | 'select' | 'file' | 'number' | 'email' | 'date' | string | null;
    required?: boolean | null;
    options?: Record<string, string> | string[] | null;
};

export type FormFieldValue = string | boolean | File | null;

type Props = {
    fields: FormFieldDefinition[];
    values: Record<string, FormFieldValue>;
    onChange: (name: string, value: FormFieldValue) => void;
    /** Validation errors keyed by field name (strip the form's prefix, such as "values.", before passing them). */
    errors?: Record<string, string | undefined>;
};

/**
 * Inputs for a list of form field definitions, as partials/form-fields.blade.php
 * drew them. A file field's value is the chosen File; submit the form with
 * Inertia's forceFormData (useForm sends files as multipart on its own).
 */
export function FormFields({ fields, values, onChange, errors = {} }: Props) {
    const __ = useTrans();

    return (
        <>
            {fields.map((field) => {
                const label = field.label || field.name;
                const required = !!field.required;
                const error = errors[field.name];
                const value = values[field.name];

                switch (field.type ?? 'text') {
                    case 'textarea':
                        return (
                            <div key={field.name}>
                                <Textarea value={(value as string) ?? ''} onChange={(event) => onChange(field.name, event.target.value)} label={label} required={required} error={error} />
                            </div>
                        );
                    case 'checkbox':
                        return (
                            <div key={field.name}>
                                <Checkbox checked={!!value} onCheckedChange={(checked) => onChange(field.name, checked)} label={label} error={error} />
                            </div>
                        );
                    case 'select': {
                        const options = Array.isArray(field.options) ? Object.fromEntries(field.options.map((option, index) => [index, option])) : (field.options ?? {});

                        return (
                            <div key={field.name}>
                                <Select value={(value as string) ?? ''} onChange={(event) => onChange(field.name, event.target.value)} label={label} required={required} error={error}>
                                    <SelectOption value="">{__('common.choose')}</SelectOption>
                                    {Object.entries(options).map(([optionValue, optionLabel]) => (
                                        <SelectOption key={optionValue} value={optionValue}>
                                            {optionLabel}
                                        </SelectOption>
                                    ))}
                                </Select>
                            </div>
                        );
                    }
                    case 'file':
                        return (
                            <div key={field.name}>
                                <WithField label={label} error={error}>
                                    <FileInput onChange={(event) => onChange(field.name, event.target.files?.[0] ?? null)} required={required} invalid={!!error} data-test="file-field" />
                                </WithField>
                            </div>
                        );
                    default: {
                        const type = ['number', 'email', 'date'].includes(field.type ?? '') ? (field.type as string) : 'text';

                        return (
                            <div key={field.name}>
                                <Input value={(value as string) ?? ''} onChange={(event) => onChange(field.name, event.target.value)} type={type} label={label} required={required} error={error} />
                            </div>
                        );
                    }
                }
            })}
        </>
    );
}
