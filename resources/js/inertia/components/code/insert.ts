import { endsWithValue, insidePlaceholder, needsBrackets, placeholderRanges } from './placeholders';

/**
 * Something the data picker inserts into: a code editor (CodeEditorHandle)
 * or a plain input or textarea (inputTarget()).
 */
export interface InsertTarget {
    text(): string;
    /** The selection, as offsets into the text. */
    caret(): { start: number; end: number };
    /** Replaces the selection, or the part between two offsets, as if typed, and focuses the field. */
    insert(text: string, start?: number, end?: number): void;
    moveCaret(offset: number): void;
    focus?(): void;
}

/**
 * A plain input or textarea as an insert target. Text goes in as if typed,
 * through the browser's insertText command, so the field's own undo and
 * redo (Cmd/Ctrl+Z) include it, and the input event that command fires
 * reaches React's onChange. Where the command is unavailable, the text is
 * set directly, which undo does not see.
 */
export function inputTarget(field: HTMLInputElement | HTMLTextAreaElement): InsertTarget {
    const caret = () => {
        const end = field.value.length;

        return { start: field.selectionStart ?? end, end: field.selectionEnd ?? end };
    };

    return {
        text: () => field.value,
        caret,
        moveCaret: (offset) => field.setSelectionRange(offset, offset),
        focus: () => field.focus(),
        insert(text, start, end) {
            const selection = caret();

            field.focus();
            field.setSelectionRange(start ?? selection.start, end ?? selection.end);

            if (document.execCommand?.('insertText', false, text)) {
                return;
            }

            field.setRangeText(text, start ?? selection.start, end ?? selection.end, 'end');
            field.dispatchEvent(new Event('input', { bubbles: true }));
        },
    };
}

/**
 * Inserts a data reference at the cursor. One picked while the cursor is
 * already inside a {{ }} placeholder goes in bare, so it becomes part of
 * that expression.
 */
export function insertReference(target: InsertTarget, path: string): void {
    target.insert(insidePlaceholder(target.text(), target.caret().start) ? path : `{{ ${path} }}`);
}

/**
 * Inserts a call to a helper function. One that works on a value goes
 * after that value, as in name.upper(): after the selected text, after
 * what the cursor follows inside a placeholder, or onto the placeholder
 * the cursor is right behind, so picking data and then a function, or one
 * function after another, builds one expression. With no value there yet,
 * the cursor lands before the dot, ready for one; otherwise between the
 * parentheses, if the function takes more.
 */
export function insertFunction(target: InsertTarget, name: string, onValue = true, takesArguments = false): void {
    const text = target.text();
    const caret = target.caret();
    let { start: from, end: to } = caret;
    let bare = insidePlaceholder(text, caret.start);

    if (! onValue) {
        target.insert(bare ? `${name}()` : `{{ ${name}() }}`);

        return;
    }

    let follows = false;

    if (from === to && bare) {
        const before = text.slice(0, from).trimEnd();

        if (endsWithValue(before.slice(before.lastIndexOf('{{') + 2))) {
            follows = true;
            from = before.length;
        }
    } else if (from === to) {
        const behind = placeholderRanges(text).closed.find(([, close]) => close === from);

        if (behind) {
            const inner = text.slice(behind[0] + 2, from - 2);

            bare = true;
            from = behind[0] + 2 + inner.length - inner.trimStart().length;
            to = caret.start - 2 - (inner.length - inner.trimEnd().length);
        }
    }

    const value = text.slice(from, to).trim();
    const call = `${needsBrackets(value) ? `(${value})` : value}.${name}()`;
    const callStart = from + (bare ? 0 : 3);

    target.insert(bare ? call : `{{ ${call} }}`, from, to);

    if (value === '' && ! follows) {
        target.moveCaret(callStart);
    } else if (takesArguments) {
        target.moveCaret(callStart + call.length - 1);
    }
}
