/**
 * The shapes the code widgets take from the server. They match what the
 * Livewire pages pass to the Blade partials, so the same PHP builds them.
 */

/**
 * One thing the data picker offers: App\Engine\Editor\DataPicker's items.
 */
export interface PickerItem {
    label: string;
    path: string;
    type: string;
}

/**
 * A heading in the data picker and what is under it: one element of what
 * DataPicker::optionsFor(), optionsForEachItem() or
 * optionsForStartingValue() return.
 */
export interface PickerGroup {
    label: string;
    items: PickerItem[];
}

/**
 * A helper function, as App\Engine\Templates\HelperFunctions::catalog()
 * lists it.
 */
export interface HelperFunction {
    name: string;
    signature: string;
    description: string;
    /** Called on a value, as in name.upper(), rather than on its own. */
    on_value: boolean;
    /** Takes something between its parentheses. */
    takes_arguments: boolean;
}

/**
 * A category of helper functions: one element of
 * HelperFunctions::catalog().
 */
export interface HelperFunctionCategory {
    label: string;
    items: HelperFunction[];
}

/**
 * What a templated field would become, as App\Engine\Editor\ExpressionPreview
 * works it out (and the Livewire previewTemplate, previewItemTemplate and
 * previewStartingValue methods return): the value, shown as text, with its
 * type, or the error that stopped it, and where the data came from.
 */
export interface Preview {
    status: 'value' | 'empty' | 'error';
    value: string;
    type: string;
    source: string;
}

/**
 * Works out a field's preview from its text. Resolves to null when there is
 * nothing to preview (the server's methods return null for text without a
 * placeholder, or text that is too long).
 */
export type PreviewCallback = (text: string) => Promise<Preview | null>;

export type CodeLanguage = 'text' | 'json';

/**
 * Whether JSON text parses: 'empty' for text that isn't JSON or has
 * nothing in it.
 */
export type JsonState = 'empty' | 'valid' | 'invalid';
