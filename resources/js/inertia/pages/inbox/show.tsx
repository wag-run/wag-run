import { Link, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { FormFields, type FormFieldDefinition, type FormFieldValue } from '@/components/form-fields';
import { Icon } from '@/components/icon';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { FieldError } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { TextLink } from '@/components/ui/link';
import { Text } from '@/components/ui/text';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/lib/i18n';
import { hasFileField, initialValues, valueErrors } from '@/pages/inbox/form-values';

type BadgeColor = 'amber' | 'green' | 'red' | 'zinc';
type Status = { label: string; color: BadgeColor };

type Props = {
    assignment: {
        title: string;
        type: 'approval' | 'task';
        typeLabel: string;
        workflowName: string;
        status: Status;
        message: string | null;
        pending: boolean;
        dueAt: string | null;
    };
    runLink: { label: string; url: string } | null;
    fields: FormFieldDefinition[];
    approval: {
        summary: string | null;
        approvers: {
            id: string;
            name: string;
            isYou: boolean;
            comment: string | null;
            responded: string | null;
            status: Status;
        }[];
    } | null;
    answer: {
        by: string;
        comment: string | null;
        values: { key: string; label: string; value: string }[];
    } | null;
    urls: { inbox: string; approve: string; reject: string; submit: string };
};

/** An approval or task from the inbox, answered by its assignee. */
export default function InboxShow({ assignment, runLink, fields, approval, answer, urls }: Props) {
    const __ = useTrans();
    const form = useForm<{
        comment: string;
        values: Record<string, FormFieldValue>;
    }>({ comment: '', values: initialValues(fields) });
    const [answering, setAnswering] = useState<'approve' | 'reject' | null>(null);
    const errors = form.errors as Record<string, string | undefined>;

    const decide = (decision: 'approve' | 'reject') => {
        setAnswering(decision);
        form.post(decision === 'approve' ? urls.approve : urls.reject, {
            preserveScroll: true,
            onFinish: () => setAnswering(null),
        });
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(urls.submit, {
            preserveScroll: true,
            forceFormData: hasFileField(fields),
        });
    };

    return (
        <section className="w-full max-w-2xl">
            <TextLink render={<Link href={urls.inbox} />} className="mb-4 inline-flex items-center gap-1 text-sm">
                <Icon name="arrow-left" variant="micro" /> {__('common.inbox')}
            </TextLink>

            <div className="mb-6 flex items-start justify-between gap-4">
                <div>
                    <Heading size="xl">{assignment.title}</Heading>
                    <Text className="mt-1">
                        {assignment.typeLabel} · {assignment.workflowName}
                        {runLink && (
                            <>
                                {' '}
                                · <TextLink render={<Link href={runLink.url} />}>{runLink.label}</TextLink>
                            </>
                        )}
                    </Text>
                </div>
                <Badge variant={assignment.status.color} data-test="assignment-status">
                    {assignment.status.label}
                </Badge>
            </div>

            {assignment.message && <div className="mb-6 rounded-xl border border-zinc-200 p-4 text-sm whitespace-pre-line dark:border-zinc-700">{assignment.message}</div>}

            {approval && (
                <div className="mb-6" data-test="approvers">
                    <div className="mb-2 flex items-baseline justify-between gap-4">
                        <Heading>{__('inbox.show.approvers')}</Heading>
                        <Text className="text-sm" data-test="approval-summary">
                            {approval.summary}
                        </Text>
                    </div>
                    <div className="divide-y divide-zinc-200 rounded-xl border border-zinc-200 text-sm dark:divide-zinc-700 dark:border-zinc-700">
                        {approval.approvers.map((approver) => (
                            <div key={approver.id} className="flex items-start gap-3 px-4 py-3" data-test="approver">
                                <div className="min-w-0 flex-1">
                                    <div className="font-medium">
                                        {approver.name}
                                        {approver.isYou && <span className="font-normal text-zinc-500"> {__('inbox.show.you')}</span>}
                                    </div>
                                    {approver.comment && <p className="mt-1 whitespace-pre-line text-zinc-600 dark:text-zinc-300">{approver.comment}</p>}
                                    {approver.responded && <div className="mt-1 text-xs text-zinc-500">{approver.responded}</div>}
                                </div>
                                <Badge size="sm" variant={approver.status.color}>
                                    {approver.status.label}
                                </Badge>
                            </div>
                        ))}
                    </div>
                </div>
            )}

            <FieldError message={errors.assignment} className="mb-4" />

            {assignment.pending ? (
                <>
                    {assignment.dueAt && <Text className="mb-4 text-sm">{assignment.dueAt}</Text>}

                    {assignment.type === 'approval' ? (
                        <div className="space-y-4">
                            <Textarea
                                value={form.data.comment}
                                onChange={(event) => form.setData('comment', event.target.value)}
                                label={__('inbox.show.comment_optional')}
                                rows={3}
                                error={form.errors.comment}
                            />
                            <div className="flex gap-2">
                                <Button variant="primary" icon="check" onClick={() => decide('approve')} loading={answering === 'approve'} disabled={form.processing} data-test="approve-button">
                                    {__('inbox.show.approve')}
                                </Button>
                                <Button variant="danger" icon="x-mark" onClick={() => decide('reject')} loading={answering === 'reject'} disabled={form.processing} data-test="reject-button">
                                    {__('inbox.show.reject')}
                                </Button>
                            </div>
                        </div>
                    ) : (
                        <form onSubmit={submit} className="space-y-6">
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
                            <Button type="submit" variant="primary" loading={form.processing} data-test="submit-task-button">
                                {__('common.submit')}
                            </Button>
                        </form>
                    )}
                </>
            ) : (
                answer && (
                    <div className="rounded-xl border border-zinc-200 p-4 text-sm dark:border-zinc-700">
                        <Text className="mb-2" data-test="answered">
                            {answer.by}
                        </Text>
                        {answer.comment && <p className="whitespace-pre-line">{answer.comment}</p>}
                        {answer.values.map((value) => (
                            <div key={value.key} className="flex gap-2">
                                <span className="text-zinc-500">{value.label}:</span> <span>{value.value}</span>
                            </div>
                        ))}
                    </div>
                )
            )}
        </section>
    );
}
