import { useForm, usePage } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { FormFields, type FormFieldDefinition, type FormFieldValue } from '@/components/form-fields';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { FieldError } from '@/components/ui/field';
import { Heading, Subheading } from '@/components/ui/heading';
import { TextLink } from '@/components/ui/link';
import { Text } from '@/components/ui/text';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/lib/i18n';
import { hasFileField, initialValues, valueErrors } from '@/pages/inbox/form-values';
import type { SharedProps } from '@/types';

type Outcome = 'approved' | 'rejected' | 'submitted' | 'expired' | 'withdrawn';

type Props = {
    assignment: {
        title: string;
        description: string;
        type: 'approval' | 'task';
        message: string | null;
        pending: boolean;
        outcome: Outcome | null;
        answeringAs: string;
    } | null;
    decision?: '' | 'approve' | 'reject';
    fields?: FormFieldDefinition[];
    urls?: { answer: string; inApp: string };
    loginUrl?: string;
};

/** x-auth-header: the card's centred title and description. */
function AuthHeader({ title, description }: { title: string; description: string }) {
    return (
        <div className="flex w-full flex-col text-center">
            <Heading size="xl" level={1}>
                {title}
            </Heading>
            <Subheading>{description}</Subheading>
        </div>
    );
}

/**
 * The form behind the buttons of an approval's or task's email. It posts
 * back to the signed link it was opened from; the answer just given comes
 * back as flash data.
 */
export default function Respond({ assignment, decision = '', fields = [], urls, loginUrl }: Props) {
    const __ = useTrans();
    const page = usePage<SharedProps>();
    const { appName } = page.props;
    const responded = (page.flash as { responded?: 'approve' | 'reject' | 'submit' } | undefined)?.responded;
    const form = useForm<{
        answer: string;
        comment: string;
        values: Record<string, FormFieldValue>;
    }>({ answer: '', comment: '', values: initialValues(fields) });
    const errors = form.errors as Record<string, string | undefined>;
    const [answering, setAnswering] = useState<'approve' | 'reject' | null>(null);

    if (!assignment || !urls) {
        return (
            <div className="flex flex-col gap-6">
                <AuthHeader title={__('inbox.respond.link_does_not_work')} description={__('inbox.respond.link_does_not_work_description')} />
                <Button variant="primary" nativeButton={false} render={<a href={loginUrl} />} data-test="respond-sign-in">
                    {__('common.log_in')}
                </Button>
            </div>
        );
    }

    const decide = (answer: 'approve' | 'reject') => {
        setAnswering(answer);
        form.transform((data) => ({ answer, comment: data.comment }));
        form.post(urls.answer, {
            preserveScroll: true,
            onFinish: () => setAnswering(null),
        });
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({ values: data.values }));
        form.post(urls.answer, {
            preserveScroll: true,
            forceFormData: hasFileField(fields),
        });
    };

    const openInApp = __('inbox.respond.open_in_app', { app: appName });

    const approveButton = (variant: 'primary' | 'ghost') => (
        <Button variant={variant} icon="check" className="w-full" onClick={() => decide('approve')} loading={answering === 'approve'} disabled={form.processing} data-test="approve-button">
            {__('inbox.show.approve')}
        </Button>
    );

    const rejectButton = (variant: 'danger' | 'ghost') => (
        <Button variant={variant} icon="x-mark" className="w-full" onClick={() => decide('reject')} loading={answering === 'reject'} disabled={form.processing} data-test="reject-button">
            {__('inbox.show.reject')}
        </Button>
    );

    return (
        <div className="flex flex-col gap-6">
            <AuthHeader title={assignment.title} description={assignment.description} />

            {responded ? (
                <Callout icon="check-circle" variant="success" data-test="respond-done">
                    {responded === 'approve'
                        ? __('inbox.show.approved_the_workflow_continues')
                        : responded === 'reject'
                          ? __('inbox.show.rejected_the_workflow_continues_down')
                          : __('inbox.show.submitted_the_workflow_continues')}
                </Callout>
            ) : !assignment.pending ? (
                <>
                    {assignment.outcome === 'approved' || assignment.outcome === 'submitted' ? (
                        <Callout icon="check-circle" variant="success" data-test="respond-closed">
                            {assignment.outcome === 'approved' ? __('inbox.respond.already_approved') : __('inbox.respond.task_completed')}
                        </Callout>
                    ) : (
                        <Callout icon="information-circle" data-test="respond-closed">
                            {assignment.outcome === 'rejected' ? __('inbox.respond.already_rejected') : assignment.outcome === 'expired' ? __('inbox.respond.expired') : __('inbox.respond.withdrawn')}
                        </Callout>
                    )}
                    <Button variant="ghost" nativeButton={false} render={<a href={urls.inApp} />}>
                        {openInApp}
                    </Button>
                </>
            ) : (
                <>
                    {assignment.message && <div className="rounded-lg border border-zinc-200 p-4 text-sm whitespace-pre-line dark:border-zinc-700">{assignment.message}</div>}

                    {assignment.type === 'task' ? (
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
                                errors={valueErrors(errors)}
                            />

                            <FieldError message={errors.assignment} />

                            <Button type="submit" variant="primary" className="w-full" loading={form.processing} data-test="submit-task-button">
                                {__('common.submit')}
                            </Button>
                        </form>
                    ) : (
                        <div className="flex flex-col gap-6">
                            <Textarea value={form.data.comment} onChange={(event) => form.setData('comment', event.target.value)} label={__('inbox.show.comment_optional')} rows={3} autoFocus />

                            <FieldError message={errors.assignment} />

                            {/* The answer the email's button asked for comes first; the other stays within reach. */}
                            <div className="flex flex-col gap-2">
                                {decision === 'approve' ? (
                                    <>
                                        {approveButton('primary')}
                                        {rejectButton('ghost')}
                                    </>
                                ) : (
                                    <>
                                        {rejectButton('danger')}
                                        {approveButton('ghost')}
                                    </>
                                )}
                            </div>
                        </div>
                    )}

                    <div className="flex flex-col items-center gap-1 text-center">
                        <Text className="text-xs text-zinc-500 dark:text-zinc-400">{assignment.answeringAs}</Text>
                        <TextLink href={urls.inApp} className="text-xs">
                            {openInApp}
                        </TextLink>
                    </div>
                </>
            )}
        </div>
    );
}
