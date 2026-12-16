/**
 * Swaps each {{ }} placeholder in JSON text for a stand-in that parses: a
 * placeholder inside a string becomes plain text, one in place of a value
 * becomes a string. restore() puts the placeholders back into text made
 * from the masked JSON. With $sameLength, each stand-in is as long as its
 * placeholder, so a place in the masked text is the same place in the text.
 */
export function maskPlaceholders(text: string, sameLength = false): { masked: string; restore: (json: string) => string } {
    const placeholders: string[] = [];
    let masked = '';
    let inString = false;

    for (let i = 0; i < text.length; i++) {
        const char = text[i];

        if (char === '{' && text[i + 1] === '{') {
            const close = text.indexOf('}}', i + 2);

            if (close !== -1) {
                const id = placeholders.push(text.slice(i, close + 2)) - 1;
                const length = close + 2 - i;

                if (sameLength) {
                    masked += inString ? 'x'.repeat(length) : `"${'x'.repeat(length - 2)}"`;
                } else {
                    masked += inString ? `__wagp${id}__` : `"__wagb${id}__"`;
                }

                i = close + 1;

                continue;
            }
        }

        if (inString && char === '\\') {
            masked += char + (text[i + 1] ?? '');
            i++;

            continue;
        }

        if (char === '"') {
            inString = ! inString;
        }

        masked += char;
    }

    return {
        masked,
        restore: (json) => json
            .replace(/"__wagb(\d+)__"/g, (match, id: string) => placeholders[Number(id)])
            .replace(/__wagp(\d+)__/g, (match, id: string) => placeholders[Number(id)]),
    };
}

/**
 * Where in $text the browser's JSON error says the problem is, or null if
 * it doesn't say: Chrome gives a position, Firefox a line and column, and
 * Safari neither.
 */
export function jsonErrorOffset(message: string, text: string): number | null {
    const last = Math.max(0, text.length - 1);
    const position = /position (\d+)/.exec(message);

    if (position) {
        return Math.min(Number(position[1]), last);
    }

    const place = /line (\d+) column (\d+)/.exec(message);

    if (place) {
        const lines = text.split('\n').slice(0, Number(place[1]) - 1);

        return Math.min(lines.reduce((offset, line) => offset + line.length + 1, 0) + Number(place[2]) - 1, last);
    }

    return /end of/i.test(message) ? last : null;
}

/**
 * Parses JSON text; with $templated, a {{ }} placeholder counts as a value.
 * Throws the browser's SyntaxError when it doesn't parse.
 */
export function parseJson(text: string, templated: boolean, sameLength = false): { value: unknown; restore: (json: string) => string } {
    const { masked, restore } = templated ? maskPlaceholders(text, sameLength) : { masked: text, restore: (json: string) => json };

    return { value: JSON.parse(masked), restore };
}
