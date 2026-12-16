import { usePage } from '@inertiajs/react';

type Translations = Record<string, unknown>;

/**
 * Reads a string from lang/en/*.php, shared by HandleInertiaRequests, the
 * way __() does in Blade: '__("workflows.index.new_workflow")', with
 * :placeholders replaced. A missing key comes back as the key itself.
 */
export function useTrans(): (key: string, replace?: Record<string, string | number>) => string {
    const { translations } = usePage<{ translations: Translations }>().props;

    return (key, replace = {}) => {
        const found = key.split('.').reduce<unknown>((node, part) => (node && typeof node === 'object' ? (node as Translations)[part] : undefined), translations);
        let text = typeof found === 'string' ? found : key;

        for (const [name, value] of Object.entries(replace)) {
            text = text.replaceAll(`:${name}`, String(value));
        }

        return text;
    };
}
