import { CodeEditor, type CodeEditorProps } from './code-editor';
import type { HelperFunctionCategory, PickerGroup, PreviewCallback } from './types';

export interface TemplateEditorProps extends Omit<CodeEditorProps, 'language' | 'templated' | 'toolbar' | 'small' | 'picker' | 'functions' | 'onPreview'> {
    /** The data picker's groups. An empty list says to connect the node to a trigger. */
    picker: PickerGroup[];
    /** HelperFunctions::catalog(). */
    functions: HelperFunctionCategory[];
    /** Works out the preview (the Livewire previewTemplate, previewItemTemplate or previewStartingValue). */
    onPreview?: PreviewCallback;
    /** Edit the text as JSON (the Blade partial's jsonWhen), such as for an object or array variable. */
    json?: boolean;
}

/**
 * An editor for text that takes {{ }} placeholders, over one line or
 * several: it colours the placeholders, suggests data and functions inside
 * them, has the Insert data menu under it and previews what the text would
 * become. partials/template-editor.
 */
export function TemplateEditor({ picker, functions, onPreview, json = false, rows = 4, ...props }: TemplateEditorProps) {
    return (
        <CodeEditor
            data-test="template-editor"
            {...props}
            rows={rows}
            language={json ? 'json' : 'text'}
            templated
            picker={picker}
            functions={functions}
            onPreview={onPreview}
        />
    );
}
