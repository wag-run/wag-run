import { useState } from 'react';
import { JsonEditor, JsonViewer, StoreValueInput, TemplateEditor, type HelperFunctionCategory, type PickerGroup, type Preview } from '@/components/code';
import { fluxSelectClasses } from '@/components/code/flux-field';
import { useTrans } from '@/lib/i18n';

/*
 * TEMPORARY, local only (/dev/code): every code widget with realistic data,
 * beside the same Blade partials on /dev/code-flux, for comparing the two
 * during the move to React. Remove with the Livewire pages.
 */

interface Props {
    picker: PickerGroup[];
    functions: HelperFunctionCategory[];
    json: string;
}

/**
 * The preview as a page would fetch it: the dev endpoint stands in for one
 * that runs App\Engine\Editor\ExpressionPreview.
 */
async function preview(text: string): Promise<Preview | null> {
    const token = decodeURIComponent(document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/)?.[1] ?? '');
    const response = await fetch('/dev/code/preview', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': token },
        body: JSON.stringify({ text }),
    });
    const data = (await response.json()) as Partial<Preview>;

    return data.status ? (data as Preview) : null;
}

export default function CodeGallery({ picker, functions, json }: Props) {
    const __ = useTrans();
    const [values, setValues] = useState({
        subject: 'Order {{ steps.fetch_order.body.id }} for {{ trigger.body.name }}',
        row: '{{ trigger.body.plan }}',
        message: 'Hi {{ trigger.body.name.upper() }},\n\nThanks for your order. Reply to {{ store.support_email }} with questions.',
        variableType: 'object',
        startingValue: '{\n  "seats": {{ trigger.body.seats }}\n}',
        body: '{\n  "email": "{{ trigger.body.email }}",\n  "seats": {{ trigger.body.seats }},\n  "plan": "pro"\n}',
        payload: '{\n  "name": "Ada",\n  "email": "ada@example.com",\n}',
        url: 'http://example.com/{{ trigger.body.plan }}',
        unconnected: '',
        storeString: 'Hello',
        storeNumber: '42',
        storeBoolean: 'true',
        storeDate: '',
        storeObject: '{\n  "plan": "pro"\n}',
        storeArray: '',
    });

    const bind = (name: keyof typeof values) => ({ value: values[name], onChange: (value: string) => setValues((current) => ({ ...current, [name]: value })) });

    return (
        <div className="mx-auto max-w-xl space-y-10 p-8">
            <section className="space-y-6">
                <h2 className="text-base font-medium text-zinc-800 dark:text-white">Template editors</h2>
                <TemplateEditor {...bind('subject')} single picker={picker} functions={functions} onPreview={preview} label="Subject" description="Placeholders can be used in this field." />
                <div className="flex items-start gap-2">
                    <div className="w-28 shrink-0">
                        <input className="block h-8 w-full rounded-md border border-zinc-200 border-b-zinc-300/80 bg-white ps-3 pe-3 font-mono text-sm text-zinc-700 shadow-xs dark:border-white/10 dark:bg-white/10 dark:text-zinc-300" defaultValue="plan" />
                    </div>
                    <div className="min-w-0 flex-1">
                        <TemplateEditor {...bind('row')} single size="sm" picker={picker} functions={functions} onPreview={preview} placeholder={__('workflows.editor.value')} />
                    </div>
                </div>
                <TemplateEditor {...bind('message')} picker={picker} functions={functions} onPreview={preview} label="Message" />
                <TemplateEditor {...bind('url')} single picker={picker} functions={functions} onPreview={preview} label="URL" error="The URL must start with https://." />
                <TemplateEditor {...bind('unconnected')} single picker={[]} functions={functions} onPreview={preview} label="Not connected" />
                <div data-flux-field className="block min-w-0 *:data-flux-label:mb-3">
                    <label data-flux-label className="inline-flex items-center text-sm font-medium text-zinc-800 dark:text-white">Type</label>
                    <select className={fluxSelectClasses()} data-flux-select-native="" value={values.variableType} onChange={(event) => setValues((current) => ({ ...current, variableType: event.target.value }))}>
                        <option value="string">String</option>
                        <option value="object">Object</option>
                    </select>
                </div>
                <TemplateEditor
                    {...bind('startingValue')}
                    rows={3}
                    picker={picker}
                    functions={functions}
                    onPreview={preview}
                    label={__('workflows.edit.starting_value')}
                    description={__('workflows.edit.starting_value_help')}
                    json={['object', 'array'].includes(values.variableType)}
                />
            </section>

            <section className="space-y-6">
                <h2 className="text-base font-medium text-zinc-800 dark:text-white">JSON editors</h2>
                <JsonEditor {...bind('body')} label="Body" description="What to send." picker={picker} functions={functions} onPreview={preview} />
                <JsonEditor {...bind('payload')} rows={10} label="Sample data for Webhook" description="What the trigger receives." />
            </section>

            <section className="space-y-6">
                <h2 className="text-base font-medium text-zinc-800 dark:text-white">Data store values</h2>
                <StoreValueInput type="string" {...bind('storeString')} label="String" />
                <StoreValueInput type="number" {...bind('storeNumber')} label="Number" />
                <StoreValueInput type="boolean" {...bind('storeBoolean')} label="Boolean" />
                <StoreValueInput type="datetime" {...bind('storeDate')} label="Date and time" />
                <StoreValueInput type="object" {...bind('storeObject')} label="Object" />
                <StoreValueInput type="array" {...bind('storeArray')} label="Array" />
            </section>

            <section className="space-y-6">
                <h2 className="text-base font-medium text-zinc-800 dark:text-white">JSON viewer</h2>
                <JsonViewer json={json} label="Step output" test="step-output" />
            </section>
        </div>
    );
}
