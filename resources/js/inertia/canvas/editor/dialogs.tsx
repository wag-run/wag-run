import { router } from '@inertiajs/react';
import { useState } from 'react';
import { JsonEditor } from '@/components/code';
import { useConfirm } from '@/components/confirm';
import { FormFields, type FormFieldValue } from '@/components/form-fields';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { Text } from '@/components/ui/text';
import { useTrans } from '@/lib/i18n';
import { useEditor } from './context';

/** The errors under a prefix, such as runValues.name, keyed by what follows it. */
function errorsUnder(errors: Record<string, string>, prefix: string): Record<string, string> {
    return Object.fromEntries(Object.entries(errors).filter(([key]) => key.startsWith(`${prefix}.`)).map(([key, message]) => [key.slice(prefix.length + 1), message]));
}

/** Run the published version, with what the Manual trigger asks for. */
export function RunDialog({ open, onOpenChange }: { open: boolean; onOpenChange: (open: boolean) => void }) {
    const __ = useTrans();
    const editor = useEditor();
    const [values, setValues] = useState<Record<string, FormFieldValue>>({});
    const [starting, setStarting] = useState(false);

    const start = (event: React.FormEvent) => {
        event.preventDefault();
        setStarting(true);
        router.post(`${editor.urls.base}/run`, { runValues: values } as never, {
            preserveState: true,
            preserveScroll: true,
            forceFormData: Object.values(values).some((value) => value instanceof File),
            onFinish: () => setStarting(false),
        });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="md:w-lg">
                <form onSubmit={start} className="space-y-6">
                    <div>
                        <DialogTitle render={<Heading size="lg" />}>{__('workflows.edit.run_name', { name: editor.workflow.name })}</DialogTitle>
                        <Text className="mt-1">{__('workflows.edit.manual_trigger_asks_for_these')}</Text>
                    </div>
                    <FormFields fields={editor.run.fields} values={values} onChange={(name, value) => setValues((current) => ({ ...current, [name]: value }))} errors={errorsUnder(editor.errors, 'runValues')} />
                    <div className="flex justify-end gap-2">
                        <DialogClose render={<Button variant="ghost" />}>{__('common.cancel')}</DialogClose>
                        <Button type="submit" variant="primary" icon="play" loading={starting} data-test="start-run-button">{__('workflows.edit.start_run')}</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Test-run the draft, with the Manual trigger's inputs or sample data shaped like what another trigger receives. */
export function TestDialog({ open, onOpenChange, payload, onPayloadChange }: { open: boolean; onOpenChange: (open: boolean) => void; payload: string; onPayloadChange: (payload: string) => void }) {
    const __ = useTrans();
    const editor = useEditor();
    const [values, setValues] = useState<Record<string, FormFieldValue>>({});
    const [starting, setStarting] = useState(false);
    const sample = editor.run.testTriggerName !== null;

    const start = (event: React.FormEvent) => {
        event.preventDefault();
        setStarting(true);
        router.post(`${editor.urls.base}/test`, (sample ? { testPayload: payload } : { testValues: values }) as never, {
            preserveState: true,
            preserveScroll: true,
            forceFormData: Object.values(values).some((value) => value instanceof File),
            onSuccess: () => onOpenChange(false),
            onFinish: () => setStarting(false),
        });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="md:w-xl">
                <form onSubmit={start} className="space-y-6">
                    <div>
                        <DialogTitle render={<Heading size="lg" />}>{__('workflows.edit.test_the_draft_of_name', { name: editor.workflow.name })}</DialogTitle>
                        <Text className="mt-1">{__('workflows.edit.a_test_run_uses_the_draft')}</Text>
                    </div>
                    {sample ? (
                        <div data-test="test-payload">
                            <JsonEditor
                                value={payload}
                                onChange={onPayloadChange}
                                rows={10}
                                label={__('workflows.edit.sample_data_for_name', { name: editor.run.testTriggerName ?? '' })}
                                description={__('workflows.edit.what_the_trigger_receives')}
                                error={editor.errors.testPayload}
                            />
                        </div>
                    ) : (
                        <FormFields fields={editor.run.testFields} values={values} onChange={(name, value) => setValues((current) => ({ ...current, [name]: value }))} errors={errorsUnder(editor.errors, 'testValues')} />
                    )}
                    <div className="flex justify-end gap-2">
                        <DialogClose render={<Button variant="ghost" />}>{__('common.cancel')}</DialogClose>
                        <Button type="submit" variant="primary" icon="beaker" loading={starting} data-test="start-test-button">{__('workflows.edit.start_test_run')}</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Every published version, with rolling back to one. */
export function VersionsDialog({ open, onOpenChange }: { open: boolean; onOpenChange: (open: boolean) => void }) {
    const __ = useTrans();
    const editor = useEditor();
    const confirm = useConfirm();

    const rollback = async (version: { number: number; rollbackUrl: string }) => {
        const ok = await confirm({
            title: __('workflows.edit.roll_back_to_version_n', { n: version.number }),
            message: __('workflows.edit.publish_version_n_again_as', { n: version.number }),
            confirm: __('workflows.edit.roll_back'),
            danger: false,
        });

        if (ok) {
            router.post(version.rollbackUrl, {}, { preserveScroll: true, onSuccess: () => onOpenChange(false) });
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="md:w-xl">
                <DialogTitle render={<Heading size="lg" />}>{__('workflows.edit.version_history')}</DialogTitle>
                <Text className="mb-4">{__('workflows.edit.each_publish_is_a_version')}</Text>
                <div className="space-y-2">
                    {editor.versions.length > 0 ? editor.versions.map((version) => (
                        <div key={version.id} className="flex items-center justify-between gap-3 rounded-lg border border-zinc-200 px-3 py-2 dark:border-zinc-700">
                            <div>
                                <div className="flex items-center gap-2">
                                    <span className="font-medium">{__('common.version_n', { n: version.number })}</span>
                                    {version.live && <Badge size="sm" variant="green">{__('workflows.edit.live')}</Badge>}
                                </div>
                                <Text className="text-xs">{version.meta}</Text>
                            </div>
                            {editor.can.publish && !version.live && <Button size="sm" variant="outline" onClick={() => rollback(version)}>{__('workflows.edit.roll_back')}</Button>}
                        </div>
                    )) : <Text>{__('workflows.edit.not_published_yet')}</Text>}
                </div>
            </DialogContent>
        </Dialog>
    );
}
