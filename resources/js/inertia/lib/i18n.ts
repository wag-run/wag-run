import { usePage } from '@inertiajs/react';

type Translations = Record<string, unknown>;
type Replace = Record<string, string | number>;

export type Translator = ((key: string, replace?: Replace) => string) & {
    /** trans_choice(): picks the plural form for count, as Laravel does. */
    choice: (key: string, count: number, replace?: Replace) => string;
};

/**
 * Reads strings from lang/en/*.php, shared once by HandleInertiaRequests,
 * the way __() and trans_choice() do in PHP:
 *
 *     const __ = useTrans();
 *     __('workflows.index.new_workflow');
 *     __.choice('navigation.account_menu_unread', unread, { count: unread });
 *
 * :placeholders are replaced, also as :Placeholder and :PLACEHOLDER. A
 * missing key comes back as the key itself.
 */
export function useTrans(): Translator {
    const { translations } = usePage<{ translations: Translations }>().props;

    return makeTranslator(translations);
}

export function makeTranslator(translations: Translations): Translator {
    const find = (key: string): string => {
        const found = key.split('.').reduce<unknown>((node, part) => (node && typeof node === 'object' ? (node as Translations)[part] : undefined), translations);

        return typeof found === 'string' ? found : key;
    };

    const translate = ((key: string, replace: Replace = {}) => replacePlaceholders(find(key), replace)) as Translator;

    translate.choice = (key, count, replace = {}) => replacePlaceholders(pluralize(find(key), count), { count, ...replace });

    return translate;
}

function replacePlaceholders(text: string, replace: Replace): string {
    // Longest names first, so :name doesn't eat the start of :name_two.
    const names = Object.keys(replace).sort((a, b) => b.length - a.length);

    for (const name of names) {
        const value = String(replace[name]);

        text = text
            .replaceAll(`:${name.toUpperCase()}`, value.toUpperCase())
            .replaceAll(`:${name.charAt(0).toUpperCase()}${name.slice(1)}`, value.charAt(0).toUpperCase() + value.slice(1))
            .replaceAll(`:${name}`, value);
    }

    return text;
}

/**
 * Laravel's MessageSelector: "{0} None|{1} One|[2,*] :count", or plain
 * "One|Many" (English rules: the first form for exactly 1).
 */
function pluralize(line: string, count: number): string {
    const segments = line.split('|');

    for (const segment of segments) {
        const match = segment.match(/^\s*([{[][^\]}]*[\]}])\s*([\s\S]*)$/);

        if (match && matchesInterval(match[1], count)) {
            return match[2];
        }
    }

    const plain = segments.map((segment) => segment.replace(/^\s*[{[][^\]}]*[\]}]\s*/, ''));

    if (plain.length === 1) {
        return plain[0];
    }

    return count === 1 ? plain[0] : plain[1];
}

function matchesInterval(interval: string, count: number): boolean {
    if (interval.startsWith('{')) {
        return interval
            .slice(1, -1)
            .split(',')
            .some((value) => Number(value.trim()) === count);
    }

    const [from, to] = interval.slice(1, -1).split(',').map((value) => value.trim());

    return (from === '*' || count >= Number(from)) && (to === '*' || count <= Number(to));
}
