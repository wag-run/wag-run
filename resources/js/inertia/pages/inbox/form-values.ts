import type { FormFieldDefinition, FormFieldValue } from '@/components/form-fields';

/** The empty answers a form starts with: unticked checkboxes, and nothing in the rest. */
export function initialValues(fields: FormFieldDefinition[]): Record<string, FormFieldValue> {
    return Object.fromEntries(fields.map((field) => [field.name, (field.type ?? 'text') === 'checkbox' ? false : null]));
}

/** A form's errors under "values.<name>", keyed by the field's name, as FormFields reads them. */
export function valueErrors(errors: Record<string, string | undefined>): Record<string, string | undefined> {
    return Object.fromEntries(
        Object.entries(errors)
            .filter(([key]) => key.startsWith('values.'))
            .map(([key, message]) => [key.slice('values.'.length), message]),
    );
}

/** Whether a form has a file field, so it has to go as multipart form data. */
export function hasFileField(fields: FormFieldDefinition[]): boolean {
    return fields.some((field) => field.type === 'file');
}
