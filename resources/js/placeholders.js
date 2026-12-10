/**
 * Finding {{ }} placeholders in text, the way the server reads them. Shared
 * by the fields' checks (app.js) and the code editor's colouring
 * (code-editor.js).
 */

/**
 * The position of the "}}" that closes a placeholder opened before $from,
 * minding quotes and braces the way the server does
 * (ExpressionTemplateEngine::closingBraces), or -1.
 */
export function closingBraces(text, from) {
    let quote = null;
    let depth = 0;

    for (let i = from; i < text.length; i++) {
        const char = text[i];

        if (quote !== null) {
            if (char === '\\') {
                i++;
            } else if (char === quote) {
                quote = null;
            }

            continue;
        }

        if (char === '"' || char === "'") {
            quote = char;
        } else if (char === '{') {
            depth++;
        } else if (char === '}') {
            if (depth === 0 && text[i + 1] === '}') {
                return i;
            }

            depth = Math.max(0, depth - 1);
        }
    }

    return -1;
}

/**
 * Where the placeholders of a text are: closed holds each one's
 * [start, end], and unclosed is where one that never closes starts, or null.
 */
export function placeholderRanges(text) {
    const closed = [];
    let offset = 0;
    let start;

    while ((start = text.indexOf('{{', offset)) !== -1) {
        const close = closingBraces(text, start + 2);

        if (close === -1) {
            return { closed, unclosed: start };
        }

        closed.push([start, close + 2]);
        offset = close + 2;
    }

    return { closed, unclosed: null };
}

/**
 * The parts of a placeholder's inside that get a colour of their own:
 * [{ kind: 'string' | 'function', from, to }], as offsets into $expression.
 */
export function expressionParts(expression) {
    const parts = [];
    const pattern = /("(?:\\.|[^"\\])*"?|'(?:\\.|[^'\\])*'?)|([A-Za-z_][A-Za-z0-9_]*)(?=\s*\()|[A-Za-z_][A-Za-z0-9_]*/g;
    let match;

    while ((match = pattern.exec(expression)) !== null) {
        if (match[1] !== undefined) {
            parts.push({ kind: 'string', from: match.index, to: match.index + match[1].length });
        } else if (match[2] !== undefined) {
            parts.push({ kind: 'function', from: match.index, to: match.index + match[2].length });
        }
    }

    return parts;
}

/**
 * Whether an expression needs brackets around it before a helper function
 * is called on it. A path, a call, a list, an object, quoted text, and a
 * decimal don't: anything else, such as a + b or a whole number, does.
 */
export function needsBrackets(expression) {
    let rest = expression.trim().replace(/"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'/g, '');
    let before;

    do {
        before = rest;
        rest = rest.replace(/\([^()[\]{}]*\)|\[[^()[\]{}]*\]|\{[^()[\]{}]*\}/g, '');
    } while (rest !== before);

    return ! /^(?:[A-Za-z_][\w.]*|\d+\.\d+)?$/.test(rest);
}

/**
 * Whether the inside of a placeholder, up to the cursor, ends with a value
 * a helper function can be called on, and not with an operator or nothing.
 */
export function endsWithValue(expression) {
    return /[\w)\]'"]$/.test(expression) && ! /(?:^|[^\w.])(?:and|or|xor|not|in|matches|contains|with)$/.test(expression);
}

/**
 * Whether a position in $text is inside a placeholder that hasn't closed
 * before it.
 */
export function insidePlaceholder(text, position) {
    const before = text.slice(0, position);
    const open = before.lastIndexOf('{{');

    return open !== -1 && before.indexOf('}}', open) === -1;
}
