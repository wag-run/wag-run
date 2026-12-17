import { CodeViewer } from './code-viewer';

export interface JsonViewerProps {
    /** The JSON text, already formatted (the server's json_encode with JSON_PRETTY_PRINT). */
    json: string;
    /** What it is, for screen readers. */
    label?: string;
    /** Its data-test name. */
    test?: string;
    /** How tall it gets, in pixels, before it scrolls. Default 320. */
    maxHeight?: number;
}

/**
 * JSON to read, such as a step's output, that folds and can be searched.
 * partials/json-viewer.
 */
export function JsonViewer({ json, label = '', test, maxHeight = 320 }: JsonViewerProps) {
    return <CodeViewer value={json} language="json" label={label} maxHeight={maxHeight} data-test={test} />;
}
