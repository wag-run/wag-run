import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHarness } from '@wag-run/sdk/testing';
import plugin from '../dist/index.mjs';

const PORTFOLIO = '9d6b8f0e-1c2a-4b3c-8d4e-5f6a7b8c9d0e';
const credentials = { 'cred-1': { type: 'token', config: { token: 'ib_test' } } };
const inputs = (more = {}) => ({ inputs: { credential: 'cred-1', ...more } });

/** A fetch that answers each request with the next of answers: [status, body]. */
const answers = (...list) => async () => {
    const [status, body] = list.length > 1 ? list.shift() : list[0];
    return new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
};

test('lists every page of portfolios with the token the host adds, without their transactions', async () => {
    const harness = createHarness(plugin, {
        credentials,
        fetch: answers(
            [200, { data: [{ id: 'p1', title: 'Retirement', holdings: [{ symbol: 'VTI' }], transactions: [{ id: 't1' }] }], meta: { last_page: 2 } }],
            [200, { data: [{ id: 'p2', title: 'Wishlist', holdings: [], transactions: [] }], meta: { last_page: 2 } }],
        ),
    });

    const result = await harness.execute('list_portfolios', inputs());

    assert.equal(result.kind, 'complete');
    assert.deepEqual(result.output, { portfolios: [{ id: 'p1', title: 'Retirement', holdings: [{ symbol: 'VTI' }] }, { id: 'p2', title: 'Wishlist', holdings: [] }], count: 2 });
    assert.deepEqual(harness.requests.map((request) => request.url), [
        'https://investbra.in/api/portfolio?sort=title&page=1&itemsPerPage=100',
        'https://investbra.in/api/portfolio?sort=title&page=2&itemsPerPage=100',
    ]);
    assert.equal(harness.requests[0].headers.authorization, 'Bearer ib_test');
});

test('lists holdings of a portfolio given by its address, leaving out sold ones', async () => {
    const harness = createHarness(plugin, { credentials, fetch: answers([200, { data: [{ symbol: 'AAPL', quantity: 10 }, { symbol: 'AAPL', quantity: 0 }], meta: { last_page: 1 } }]) });

    const result = await harness.execute('list_holdings', inputs({ portfolio: `https://investbra.in/portfolio/${PORTFOLIO.toUpperCase()}`, symbol: ' aapl ' }));

    assert.deepEqual(result.output, { holdings: [{ symbol: 'AAPL', quantity: 10 }], count: 1 });
    const url = new URL(harness.requests[0].url);
    assert.equal(url.searchParams.get('filter[portfolio_id]'), PORTFOLIO);
    assert.equal(url.searchParams.get('filter[symbol]'), 'AAPL');
});

test('keeps a symbol inside its path segment', async () => {
    const harness = createHarness(plugin, { credentials, fetch: answers([200, { symbol: 'BRK.B', quantity: 3 }]) });

    await harness.execute('get_holding', inputs({ portfolio: PORTFOLIO, symbol: 'brk.b/../../me' }));

    assert.equal(harness.requests[0].url, `https://investbra.in/api/holding/${PORTFOLIO}/BRK.B%2F..%2F..%2FME`);
});

test('records a sale with its price as the sale price', async () => {
    const harness = createHarness(plugin, { credentials, fetch: answers([201, { id: 't9', symbol: 'AAPL', transaction_type: 'SELL' }]) });

    const result = await harness.execute('add_transaction', inputs({ portfolio: PORTFOLIO, transaction_type: 'SELL', symbol: 'aapl', quantity: ' 2 ', price: '190.5', currency: 'usd', date: '2026-11-25T10:00:00Z' }));

    assert.equal(result.kind, 'complete');
    assert.deepEqual(JSON.parse(harness.requests[0].body), {
        portfolio_id: PORTFOLIO, symbol: 'AAPL', transaction_type: 'SELL', quantity: 2, sale_price: 190.5, currency: 'USD', date: '2026-11-25',
    });
});

test('fails without asking Investbrain when the portfolio is not an id or address', async () => {
    const harness = createHarness(plugin, { credentials, fetch: answers([200, {}]) });

    const result = await harness.execute('get_holding', inputs({ portfolio: 'my retirement', symbol: 'AAPL' }));

    assert.deepEqual([result.kind, result.retryable], ['fail', false]);
    assert.match(result.message, /not a portfolio ID/);
    assert.equal(harness.requests.length, 0);
});

test('retries server errors and rate limits but not refusals', async () => {
    for (const [status, retryable] of [[404, false], [422, false], [429, true], [503, true]]) {
        const harness = createHarness(plugin, { credentials, fetch: answers([status, { message: 'Nope' }]) });

        const result = await harness.execute('get_quote', inputs({ symbol: 'AAPL' }));

        assert.deepEqual([result.kind, result.retryable, result.message], ['fail', retryable, `Investbrain answered ${status}: Nope`]);
    }
});

test('the first poll only notes what is there; later ones start runs for new buys and sales, oldest first', async () => {
    const page = (ids) => [200, { data: ids.map((id) => ({ id, symbol: 'AAPL', transaction_type: 'BUY', split: id === 't4' })), meta: { last_page: 1 } }];

    const first = await createHarness(plugin, { credentials, fetch: answers(page(['t2', 't1'])) }).poll('new_transaction', inputs());
    assert.deepEqual(first, { items: [], cursor: { seen: ['t2', 't1'] } });

    const later = await createHarness(plugin, { credentials, fetch: answers(page(['t5', 't4', 't3', 't2', 't1'])) }).poll('new_transaction', { ...inputs(), cursor: first.cursor });
    assert.deepEqual(later.items.map((item) => item.id), ['t3', 't5'], 'the split t4 is left out');
    assert.deepEqual(later.cursor.seen, ['t5', 't4', 't3', 't2', 't1']);
});
