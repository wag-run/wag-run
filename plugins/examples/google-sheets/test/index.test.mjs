import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHarness } from '@wag-run/sdk/testing';
import plugin from '../dist/index.mjs';

const credentials = { 'google-1': { type: 'google', config: { access_token: 'ya29.test' } } };
const sheet = (more = {}) => ({ inputs: { credential: 'google-1', spreadsheet: 'https://docs.google.com/spreadsheets/d/abc123_-X/edit#gid=0', sheet: 'Orders', ...more } });

const SHEET = [
    ['Email', 'Status', 'Total', 'Total'],
    ['ada@example.com', 'paid', 30, 31],
    [],
    ['grace@example.com', '', 12.5],
];

/** A fetch that answers each request with the next of answers: [status, body]. */
const answers = (...list) => async () => {
    const [status, body] = list.length > 1 ? list.shift() : list[0];
    return new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
};

test('reads rows by header with the connection\'s access token, skipping empty rows', async () => {
    const harness = createHarness(plugin, { credentials, fetch: answers([200, { range: '\'Orders\'!A1:D4', values: SHEET }]) });

    const result = await harness.execute('read_sheet_rows', sheet());

    assert.equal(result.kind, 'complete');
    assert.deepEqual(result.output.headers, ['Email', 'Status', 'Total', 'Total (D)']);
    assert.deepEqual(result.output.rows, [
        { row: 2, value: { Email: 'ada@example.com', Status: 'paid', Total: 30, 'Total (D)': 31 } },
        { row: 4, value: { Email: 'grace@example.com', Status: '', Total: 12.5, 'Total (D)': '' } },
    ]);
    assert.equal(harness.requests[0].headers.authorization, 'Bearer ya29.test');
    assert.equal(harness.requests[0].url, 'https://sheets.googleapis.com/v4/spreadsheets/abc123_-X/values/%27Orders%27?majorDimension=ROWS&valueRenderOption=UNFORMATTED_VALUE&dateTimeRenderOption=FORMATTED_STRING');
});

test('keeps only rows where a column holds a value, matching numbers as numbers', async () => {
    const harness = createHarness(plugin, { credentials, fetch: answers([200, { range: '\'Orders\'!B2:D4', values: SHEET.slice(1) }]) });

    const result = await harness.execute('read_sheet_rows', sheet({ cells: 'B2:D4', headers: false, match_column: 'd', match_value: '12.50' }));

    assert.deepEqual(result.output.rows, [{ row: 4, value: { B: 'grace@example.com', C: '', D: 12.5, E: '' } }]);
});

test('fails without retrying when the column does not exist', async () => {
    const harness = createHarness(plugin, { credentials, fetch: answers([200, { range: '\'Orders\'!A1:D4', values: SHEET }]) });

    const result = await harness.execute('read_sheet_rows', sheet({ match_column: 'Refunded' }));

    assert.deepEqual([result.kind, result.retryable], ['fail', false]);
    assert.match(result.message, /no column "Refunded"/);
});

test('adds a row of values as if typed', async () => {
    const harness = createHarness(plugin, { credentials, fetch: answers([200, { updates: { updatedRange: '\'Orders\'!A5:C5', updatedRows: 1 } }]) });

    const result = await harness.execute('append_sheet_row', sheet({ values: [{ value: 'linus@example.com' }, { value: 'new' }, { value: ['a', 1] }] }));

    assert.deepEqual(result.output, { range: '\'Orders\'!A5:C5', rows: 1 });
    assert.match(harness.requests[0].url, /values\/%27Orders%27:append\?valueInputOption=USER_ENTERED&insertDataOption=INSERT_ROWS$/);
    assert.deepEqual(JSON.parse(harness.requests[0].body), { majorDimension: 'ROWS', values: [['linus@example.com', 'new', '["a",1]']] });
});

test('updates every row whose column holds a value, by header or letter', async () => {
    const harness = createHarness(plugin, { credentials, fetch: answers([200, { range: '\'Orders\'!A1:D4', values: SHEET }], [200, {}]) });

    const result = await harness.execute('update_sheet_row', sheet({ find_by: 'value', match_column: 'email', match_value: ' ada@example.com ', values: { Status: 'shipped', D: '0' } }));

    assert.deepEqual(result.output, { rows: 1, row_numbers: [2] });
    assert.deepEqual(JSON.parse(harness.requests[1].body), {
        valueInputOption: 'USER_ENTERED',
        data: [{ range: '\'Orders\'!B2', values: [['shipped']] }, { range: '\'Orders\'!D2', values: [['0']] }],
    });
});

test('refuses a row number that is not a whole number of 1 or more', async () => {
    const harness = createHarness(plugin, { credentials, fetch: answers([200, {}]) });

    const result = await harness.execute('update_sheet_row', sheet({ find_by: 'number', row: '2.5', values: { Status: 'x' } }));

    assert.deepEqual([result.kind, result.message], ['fail', 'The row number must be a whole number of 1 or more, not "2.5".']);
    assert.equal(harness.requests.length, 0);
});

test('retries Google\'s server errors and passes on its message', async () => {
    const harness = createHarness(plugin, { credentials, fetch: answers([503, { error: { message: 'Backend Error' } }]) });

    const result = await harness.execute('read_sheet_rows', sheet());

    assert.deepEqual([result.kind, result.retryable, result.message], ['fail', true, 'Google answered 503: Backend Error']);
});

test('the first poll notes the row count; later ones start runs for the rows past it', async () => {
    const read = (values) => [200, { range: '\'Orders\'!A1:D9', values }];

    const first = await createHarness(plugin, { credentials, fetch: answers(read(SHEET)) }).poll('new_sheet_row', sheet());
    assert.deepEqual(first, { items: [], cursor: { rows: 4 } });

    const later = await createHarness(plugin, { credentials, fetch: answers(read([...SHEET, ['linus@example.com', 'new', 5]])) }).poll('new_sheet_row', { ...sheet(), cursor: first.cursor });
    assert.deepEqual(later, { items: [{ row: 5, value: { Email: 'linus@example.com', Status: 'new', Total: 5, 'Total (D)': '' } }], cursor: { rows: 5 } });
});
