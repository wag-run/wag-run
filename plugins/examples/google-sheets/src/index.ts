// Google Sheets as a TypeScript plugin: a port of the Google Sheets nodes in
// wag-run/managed-nodes, to try the plugin contract on a real integration.
//
// A row is its number in the sheet, so a later node can change it, and its
// values, keyed by the headers in the first row read or by column letter:
//
//     { row: 2, value: { Email: 'ada@example.com', Status: '' } }
//
// The Google account is the plugin's own OAuth credential: each person
// connects their account through an OAuth app registered at Google, set up
// once in the workspace as an "OAuth app" credential.
import { defineNode, defineOAuthCredential, definePlugin, defineTrigger, field, output, type Context, type HttpResponse, type Json, type StepResult } from '@wag-run/sdk';

const API = 'https://sheets.googleapis.com/v4/spreadsheets';

/** The most rows one Read rows step returns: what a For loop takes. */
const MAX_ROWS = 10000;

/** The most runs one check starts. Rows past them start runs at the next check. */
const MAX_EVENTS = 100;

type Cell = Json;
type Row = { row: number; value: Record<string, Cell> };
type Sheet = { credential: string; spreadsheet: string; sheet: string };

/** A failure the step reports as is, retried only when it says so. */
class Problem extends Error {
    constructor(message: string, readonly retryable = false) {
        super(message);
    }
}

const sheetInputs = (templated = true) => [
    field.credential('credential', 'Google account', {
        required: true,
        credentialTypes: ['google'],
        description: 'The Google account the node acts as.',
    }),
    field.text('spreadsheet', 'Spreadsheet', { required: true, templated, description: 'Its URL or ID.' }),
    field.text('sheet', 'Sheet', { required: true, default: 'Sheet1', templated }),
];

/** Like PHP's rawurlencode: encodeURIComponent leaves !'()* as they are. */
const encode = (value: string) => encodeURIComponent(value).replace(/[!'()*]/g, (c) => `%${c.charCodeAt(0).toString(16).toUpperCase()}`);

/** The spreadsheet's id, from the id itself or its URL, ready for a path. */
function spreadsheetId(value: unknown): string {
    const text = String(value ?? '').trim();
    const id = text.match(/\/spreadsheets\/d\/([A-Za-z0-9_-]+)/)?.[1] ?? text;

    if (id === '') {
        throw new Problem('Give the spreadsheet\'s URL or ID.');
    }

    return encode(id);
}

/** A sheet's cells in A1 notation, such as 'Orders'!A1:C: the whole sheet when cells is empty. */
function a1(sheet: unknown, cells = ''): string {
    const name = String(sheet ?? '').trim();

    if (name === '') {
        throw new Problem('Give the sheet\'s name, such as Sheet1.');
    }

    return `'${name.replaceAll('\'', '\'\'')}'${cells.trim() === '' ? '' : `!${cells.trim()}`}`;
}

/** The letter of the column index places from A: 0 is A, 26 is AA. */
function columnLetter(index: number): string {
    let letter = '';

    for (index++; index > 0; index = Math.floor((index - 1) / 26)) {
        letter = String.fromCharCode(65 + ((index - 1) % 26)) + letter;
    }

    return letter;
}

/** How many places from A the column with letter is: A is 0. */
function columnIndex(letter: string): number {
    return [...letter.toUpperCase()].reduce((index, character) => index * 26 + character.charCodeAt(0) - 64, 0) - 1;
}

const text = (value: Cell): string => (
    typeof value === 'boolean' ? (value ? 'TRUE' : 'FALSE')
        : value === null || value === undefined ? ''
            : typeof value === 'object' ? JSON.stringify(value)
                : String(value)
).trim();

const numeric = (value: string) => /^[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?$/.test(value);

/** Whether a cell holds value: the same text, ignoring spaces at the ends, or the same number. */
function matches(cell: Cell, value: Cell): boolean {
    const [a, b] = [text(cell), text(value)];

    return numeric(a) && numeric(b) ? Number(a) === Number(b) : a === b;
}

/** A value to write to a cell: lists and objects as JSON. */
const cellValue = (value: Cell): Cell => (value !== null && typeof value === 'object' ? JSON.stringify(value) : value);

/**
 * Each column's key: its header from the first row, or its letter when the
 * sheet has no headers or the header is blank. A repeated header gets its
 * letter added, such as "Total (D)".
 */
function keys(values: Cell[][], headers: boolean, firstColumn = 0): string[] {
    const width = Math.max(0, ...values.map((row) => row.length));
    const result: string[] = [];

    for (let index = 0; index < width; index++) {
        const letter = columnLetter(firstColumn + index);
        const header = headers ? values[0]?.[index] ?? '' : '';
        const name = typeof header === 'object' ? '' : String(header).trim();
        const key = name === '' ? letter : name;
        result.push(result.includes(key) ? `${key} (${letter})` : key);
    }

    return result;
}

/** One row: its number and its values by key, or null when it's empty. */
function row(names: string[], cells: Cell[], number: number): Row | null {
    if (cells.every((cell) => cell === '' || cell === null)) {
        return null;
    }

    return { row: number, value: Object.fromEntries(names.map((name, index) => [name, cells[index] ?? ''])) };
}

/** The rows, leaving out the header row, empty rows, and rows keep turns down. */
function rows(values: Cell[][], names: string[], headers: boolean, firstRow = 1, keep?: (cells: Cell[]) => boolean): Row[] {
    return values.flatMap((cells, index) => {
        if (headers && index === 0) {
            return [];
        }

        const found = row(names, cells, firstRow + index);

        return found && (!keep || keep(cells)) ? [found] : [];
    });
}

/** Where the column named name is, counted from A: by its key, exactly and then ignoring case, or as a letter such as C. */
function column(name: string, names: string[], firstColumn = 0): number | null {
    const wanted = name.trim();
    let index = names.indexOf(wanted);

    if (index === -1) {
        index = names.map((key) => key.toLowerCase()).indexOf(wanted.toLowerCase());
    }

    if (index !== -1) {
        return firstColumn + index;
    }

    return /^[A-Za-z]{1,3}$/.test(wanted) ? columnIndex(wanted) : null;
}

const noSuchColumn = (name: string) => new Problem(`The sheet has no column "${name}". Use a header from its first row, or a column letter such as C.`);

function failure(response: HttpResponse): Problem {
    const body = response.body as { error?: { message?: string } } | string | null;
    const message = typeof body === 'object' && body?.error?.message ? body.error.message : String(body ?? '').trim().slice(0, 300);

    return new Problem(`Google answered ${response.status}: ${message}`, response.status >= 500 || response.status === 408 || response.status === 429);
}

async function api(ctx: Context<{ credential: string }>, method: 'GET' | 'POST', path: string, options: { query?: Record<string, string>; body?: Json } = {}): Promise<Record<string, Json>> {
    let response: HttpResponse;

    try {
        response = await ctx.http.request({ method, url: `${API}/${path}`, credential: ctx.inputs.credential, headers: { accept: 'application/json' }, timeout: 30, ...options });
    } catch (error: any) {
        if (error?.code === 'connection_failed') {
            throw new Problem(`Couldn't reach Google: ${error.message}`, true);
        }

        throw error;
    }

    if (!response.ok) {
        throw failure(response);
    }

    return (response.body ?? {}) as Record<string, Json>;
}

/**
 * The values in a range, with the row and column they start at. Numbers and
 * booleans come as such and dates as they're shown; empty rows and columns
 * after the last value are left out.
 */
async function read(ctx: Context<{ credential: string }>, spreadsheet: string, range: string): Promise<{ row: number; column: number; values: Cell[][] }> {
    const body = await api(ctx, 'GET', `${spreadsheet}/values/${encode(range)}`, {
        query: { majorDimension: 'ROWS', valueRenderOption: 'UNFORMATTED_VALUE', dateTimeRenderOption: 'FORMATTED_STRING' },
    });
    const answered = String(body.range ?? '');
    const start = (answered.includes('!') ? answered.slice(answered.lastIndexOf('!') + 1) : '').match(/^([A-Za-z]*)(\d*)/);

    return {
        row: start?.[2] ? Number(start[2]) : 1,
        column: start?.[1] ? columnIndex(start[1]) : 0,
        values: ((body.values ?? []) as Cell[][]).map((cells) => [...cells]),
    };
}

/** Run an action on a sheet, turning a Problem into the step's failure. */
const action = <Inputs extends Sheet>(run: (ctx: Context<Inputs>, spreadsheet: string) => Promise<Json | StepResult>) => async (ctx: Context<Inputs>): Promise<StepResult> => {
    try {
        const result = await run(ctx, spreadsheetId(ctx.inputs.spreadsheet));

        return (result as StepResult)?.$wag === 'result' ? result as StepResult : ctx.complete(result as Json);
    } catch (error) {
        if (error instanceof Problem) {
            return ctx.fail(error.message, { retryable: error.retryable });
        }

        throw error;
    }
};

const common = { category: 'Google Sheets (plugin)', icon: 'table-cells' };

const readRows = defineNode<Sheet & { cells?: string; headers?: boolean; match_column?: string; match_value?: Cell }>({
    ...common,
    key: 'read_sheet_rows',
    label: 'Read rows from sheet',
    description: 'Reads the rows of a Google Sheets spreadsheet as a list.',
    inputs: [
        ...sheetInputs(),
        field.text('cells', 'Cells', { description: 'Such as A:D or A1:D100. Leave empty for the whole sheet.' }),
        field.boolean('headers', 'First row is headers', { default: true, description: 'Names each value by its column\'s header. Turned off, values are named by column letter, such as A.' }),
        field.text('match_column', 'Only rows where column', { description: 'A header, or a column letter such as C. Leave it empty to read every row.' }),
        field.text('match_value', 'Equals', { description: 'Keeps the rows whose value in that column is exactly this. Leave it empty to keep the rows where that column is empty.' }),
    ],
    outputs: [
        output.array('rows', 'Rows', { description: 'Each row\'s number as row, and its values by header as value.' }),
        output.number('count', 'Row count'),
        output.array('headers', 'Headers', { description: 'The name each column\'s values are under.' }),
    ],
    execute: action(async (ctx, spreadsheet) => {
        const range = await read(ctx, spreadsheet, a1(ctx.inputs.sheet, ctx.inputs.cells ?? ''));
        const headers = ctx.inputs.headers ?? true;
        const names = keys(range.values, headers, range.column);
        const wanted = String(ctx.inputs.match_column ?? '').trim();
        let keep: ((cells: Cell[]) => boolean) | undefined;

        if (wanted !== '') {
            const index = column(wanted, names, range.column);

            if (index === null) {
                throw noSuchColumn(wanted);
            }

            keep = (cells) => matches(cells[index - range.column] ?? '', ctx.inputs.match_value ?? '');
        }

        const found = rows(range.values, names, headers, range.row, keep);

        if (found.length > MAX_ROWS) {
            throw new Problem(`The sheet has ${found.length} rows, more than the ${MAX_ROWS} one node reads. Narrow it with Cells or Only rows where column.`);
        }

        return { rows: found, count: found.length, headers: names };
    }),
});

const addRow = defineNode<Sheet & { values: Array<{ value: Cell } | Cell> }>({
    ...common,
    key: 'append_sheet_row',
    label: 'Add row to sheet',
    description: 'Adds a row to a Google Sheets spreadsheet.',
    inputs: [
        ...sheetInputs(),
        field.list('values', 'Values', {
            required: true,
            default: [{ value: '' }],
            description: 'One per column, from the first column.',
            fields: [field.text('value', 'Value')],
        }),
    ],
    outputs: [output.string('range', 'Updated range'), output.number('rows', 'Rows added')],
    execute: action(async (ctx, spreadsheet) => {
        const values = (ctx.inputs.values ?? []).map((item) => cellValue(item !== null && typeof item === 'object' && 'value' in item ? item.value : item as Cell));
        const body = await api(ctx, 'POST', `${spreadsheet}/values/${encode(a1(ctx.inputs.sheet))}:append`, {
            query: { valueInputOption: 'USER_ENTERED', insertDataOption: 'INSERT_ROWS' },
            body: { majorDimension: 'ROWS', values: [values] },
        });
        const updates = (body.updates ?? {}) as Record<string, Json>;

        return { range: updates.updatedRange ?? null, rows: Number(updates.updatedRows ?? 1) };
    }),
});

const updateRow = defineNode<Sheet & { find_by: string; row?: Cell; match_column?: string; match_value?: Cell; values: Record<string, Cell> }>({
    ...common,
    key: 'update_sheet_row',
    label: 'Update row in sheet',
    description: 'Changes cells in a row of a Google Sheets spreadsheet.',
    inputs: [
        ...sheetInputs(),
        field.select('find_by', 'Find the row by', { required: true, default: 'number', options: { number: 'Its row number', value: 'A value in a column' } }),
        field.number('row', 'Row number', { templated: true, description: 'Such as {{ item.row }} from Read rows from sheet, or {{ trigger.row }} from New row in sheet.', visibleWhen: { find_by: 'number' } }),
        field.text('match_column', 'Where column', { description: 'A header, or a column letter such as C.', visibleWhen: { find_by: 'value' } }),
        field.text('match_value', 'Equals', { description: 'Every row whose value in that column is exactly this is changed.', visibleWhen: { find_by: 'value' } }),
        field.keyValue('values', 'New values', { required: true, description: 'A column\'s header, or its letter, and the value to put in it. Columns left out keep their values.' }),
    ],
    outputs: [output.number('rows', 'Rows updated'), output.array('row_numbers', 'Row numbers')],
    execute: action(async (ctx, spreadsheet) => {
        const values = Object.entries(ctx.inputs.values ?? {}).filter(([name]) => name.trim() !== '');

        if (values.length === 0) {
            throw new Problem('Add at least one column to change.');
        }

        const byValue = ctx.inputs.find_by === 'value';
        const matchColumn = String(ctx.inputs.match_column ?? '').trim();
        const number = Number(text(ctx.inputs.row ?? ''));

        if (byValue && matchColumn === '') {
            throw new Problem('Choose the column whose value finds the row.');
        }

        if (!byValue && !(Number.isInteger(number) && number >= 1 && text(ctx.inputs.row ?? '') !== '')) {
            throw new Problem(`The row number must be a whole number of 1 or more, not "${text(ctx.inputs.row ?? '')}".`);
        }

        const range = await read(ctx, spreadsheet, a1(ctx.inputs.sheet, byValue ? '' : '1:1'));
        const names = keys(range.values.slice(0, 1), true);
        const columns = new Map(values.map(([name]) => [name, column(name, names) ?? (() => { throw noSuchColumn(name); })()]));
        let numbers = [number];

        if (byValue) {
            const index = column(matchColumn, names) ?? (() => { throw noSuchColumn(matchColumn); })();
            numbers = rows(range.values, names, true, 1, (cells) => matches(cells[index] ?? '', ctx.inputs.match_value ?? '')).map((found) => found.row);
        }

        if (numbers.length === 0) {
            return { rows: 0, row_numbers: [] };
        }

        await api(ctx, 'POST', `${spreadsheet}/values:batchUpdate`, {
            body: {
                valueInputOption: 'USER_ENTERED',
                data: numbers.flatMap((target) => values.map(([name, value]) => ({
                    range: a1(ctx.inputs.sheet, `${columnLetter(columns.get(name) as number)}${target}`),
                    values: [[cellValue(value)]],
                }))),
            },
        });

        return { rows: numbers.length, row_numbers: numbers };
    }),
});

// Google Sheets has no webhooks: read the sheet and remember how many rows it
// had, so each row past that count is new. Rows deleted lower the count, and
// the rows that take their place count as new again. The first check only
// notes the count, so a new workflow doesn't start a run for every row.
const newRow = defineTrigger<Sheet>({
    ...common,
    key: 'new_sheet_row',
    label: 'New row in sheet',
    description: 'Starts the workflow when a row is added to a Google Sheets spreadsheet.',
    inputs: sheetInputs(false),
    outputs: [
        output.number('row', 'Row number'),
        output.object('value', 'Values', { description: 'The row\'s values by its column\'s header, such as trigger.value.Email.' }),
    ],
    pollEvery: 300,
    async poll(ctx, cursor) {
        const { values } = await read(ctx, spreadsheetId(ctx.inputs.spreadsheet), a1(ctx.inputs.sheet));
        const last = values.length;
        const seen = cursor === null ? last : Number((cursor as { rows?: number }).rows ?? last);

        if (last <= seen) {
            return { items: [], cursor: { rows: last } };
        }

        const names = keys(values, true);
        const items: Json[] = [];
        let through = Math.max(seen, 1);

        for (let index = Math.max(seen, 1); index < last && items.length < MAX_EVENTS; index++) {
            through = index + 1;
            const found = row(names, values[index], index + 1);

            if (found) {
                items.push(found);
            }
        }

        return { items, cursor: { rows: through } };
    },
});

export default definePlugin({
    label: 'Google Sheets (plugin)',
    description: 'Watch a Google Sheet for new rows, and read, add, and update rows.',
    // Google's consent page and token endpoint, as well as the API: an
    // OAuth credential's URLs must be on hosts the plugin may reach.
    hosts: ['sheets.googleapis.com', 'accounts.google.com', 'oauth2.googleapis.com'],
    credentials: [
        defineOAuthCredential({
            key: 'google',
            label: 'Google account',
            description: 'A Google account, connected through an OAuth app registered in Google Cloud with the Google Sheets API enabled.',
            authorizeUrl: 'https://accounts.google.com/o/oauth2/v2/auth',
            tokenUrl: 'https://oauth2.googleapis.com/token',
            scopes: ['https://www.googleapis.com/auth/spreadsheets'],
            // A refresh token, so the connection keeps working after an hour.
            authorizeParameters: { access_type: 'offline', prompt: 'consent' },
        }),
    ],
    nodes: [readRows, addRow, updateRow],
    triggers: [newRow],
});
