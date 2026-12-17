import { CodeBracketIcon } from '@heroicons/react/16/solid';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/lib/i18n';
import { CodeEditor, type CodeEditorProps } from './code-editor';
import { DataPicker } from './data-picker';
import type { HelperFunctionCategory, PickerGroup, PreviewCallback } from './types';

export interface JsonEditorProps extends Omit<CodeEditorProps, 'language' | 'templated' | 'toolbar' | 'small' | 'single' | 'size' | 'picker' | 'functions' | 'onPreview'> {
    /** The data picker's groups, if the field takes placeholders; null (default) if it doesn't. */
    picker?: PickerGroup[] | null;
    /** HelperFunctions::catalog(), when there is a picker. */
    functions?: HelperFunctionCategory[];
    /** Works out the preview, when there is a picker. */
    onPreview?: PreviewCallback;
}

/**
 * An editor for JSON: it checks the JSON as you type, underlines what is
 * wrong and formats it on request. With a data picker, {{ }} placeholders
 * count as values, so a templated body can still be checked, and the
 * editor suggests data inside them. partials/json-editor.
 */
export function JsonEditor({ picker = null, functions = [], onPreview, rows = 8, ...props }: JsonEditorProps) {
    const __ = useTrans();

    return (
        <CodeEditor
            data-test="json-editor"
            {...props}
            rows={rows}
            small
            language="json"
            templated={picker !== null}
            picker={picker}
            functions={functions}
            onPreview={picker !== null ? onPreview : undefined}
            toolbar={({ editor, jsonState, jsonError, pickerOwner }) => (
                <div className="mt-1 flex flex-wrap items-center gap-2">
                    <Button type="button" size="xs" variant="subtle" onClick={() => editor.format()} data-test="json-format">
                        <CodeBracketIcon data-icon="inline-start" className="size-4" />
                        {__('workflows.editor.format_json')}
                    </Button>
                    {picker !== null ? <DataPicker groups={picker} functions={functions} target={() => editor} owner={pickerOwner} inRow /> : null}
                    <span className="text-xs text-green-600 dark:text-green-400" style={jsonState === 'valid' ? undefined : { display: 'none' }} data-test="json-valid">
                        {__('workflows.editor.valid_json')}
                    </span>
                    <span className="text-xs text-red-600 dark:text-red-400" style={jsonState === 'invalid' ? undefined : { display: 'none' }} data-test="json-invalid">
                        {__('workflows.editor.not_valid_json', { error: jsonError })}
                    </span>
                </div>
            )}
        />
    );
}
