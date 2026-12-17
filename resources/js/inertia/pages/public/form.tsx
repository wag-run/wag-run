import { useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { FormFields, type FormFieldDefinition, type FormFieldValue } from '@/components/form-fields';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Heading, Subheading } from '@/components/ui/heading';
import { useTrans } from '@/lib/i18n';
import { hasFileField, initialValues, valueErrors } from '@/pages/inbox/form-values';

type Props = {
    heading: string;
    description: string;
    successMessage: string;
    accepting: boolean;
    fields: FormFieldDefinition[];
    submitUrl: string;
};

/**
 * A Form trigger's public page. A response starts a run; the thanks come
 * back as flash data, so a reload shows the empty form again.
 */
export default function PublicForm({ heading, description, successMessage, accepting, fields, submitUrl }: Props) {
    const __ = useTrans();
    const submitted = (usePage().flash as { submitted?: boolean } | undefined)?.submitted;
    const form = useForm<{ values: Record<string, FormFieldValue> }>({
        values: initialValues(fields),
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(submitUrl, {
            preserveScroll: true,
            forceFormData: hasFileField(fields),
        });
    };

    return (
        <div className="flex flex-col gap-6">
            <div className="flex w-full flex-col text-center">
                <Heading size="xl" level={1}>
                    {heading}
                </Heading>
                <Subheading>{description}</Subheading>
            </div>

            {submitted ? (
                <Callout icon="check-circle" variant="success">
                    {successMessage}
                </Callout>
            ) : !accepting ? (
                <Callout icon="pause-circle" data-test="form-not-accepting">
                    {__('forms.show.not_accepting_responses')}
                </Callout>
            ) : (
                <form onSubmit={submit} className="flex flex-col gap-6">
                    <FormFields
                        fields={fields}
                        values={form.data.values}
                        onChange={(name, value) =>
                            form.setData('values', {
                                ...form.data.values,
                                [name]: value,
                            })
                        }
                        errors={valueErrors(form.errors as Record<string, string | undefined>)}
                    />

                    <Button type="submit" variant="primary" className="w-full" loading={form.processing} data-test="submit-form-button">
                        {__('common.submit')}
                    </Button>
                </form>
            )}
        </div>
    );
}
