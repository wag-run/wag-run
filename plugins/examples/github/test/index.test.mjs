import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHarness } from '@wag-run/sdk/testing';
import plugin from '../dist/index.mjs';

const credentials = { 'cred-1': { type: 'token', config: { token: 'ghp_test' } } };
const respond = (status, body) => async () => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });

test('creates an issue with the token the host adds', async () => {
    const harness = createHarness(plugin, { credentials, fetch: respond(201, { id: 9007199254740993, number: 7, title: 'Broken', html_url: 'https://github.com/a/b/issues/7', state: 'open', user: { login: 'octo' }, created_at: '2026-12-05T00:00:00Z' }) });

    const result = await harness.execute('create_issue', { inputs: { credential: 'cred-1', owner: 'a', repo: 'b', title: 'Broken', labels: 'bug, p1' } });

    assert.equal(result.kind, 'complete');
    assert.equal(result.output.number, 7);
    assert.equal(harness.requests[0].url, 'https://api.github.com/repos/a/b/issues');
    assert.equal(harness.requests[0].headers.authorization, 'Bearer ghp_test');
    assert.deepEqual(JSON.parse(harness.requests[0].body).labels, ['bug', 'p1']);
});

test('fails without retrying when GitHub refuses', async () => {
    const harness = createHarness(plugin, { credentials, fetch: respond(404, { message: 'Not Found' }) });

    const result = await harness.execute('create_issue', { inputs: { credential: 'cred-1', owner: 'a', repo: 'b', title: 'x' } });

    assert.deepEqual([result.kind, result.retryable], ['fail', false]);
    assert.match(result.message, /Not Found/);
});

test('polls for issues newer than the cursor, oldest first', async () => {
    const list = [3, 2, 1].map((number) => ({ id: number, number, title: `#${number}`, html_url: '', state: 'open', user: null, created_at: '' }));
    const harness = createHarness(plugin, { credentials, fetch: respond(200, [...list, { id: 99, number: 4, pull_request: {} }]) });

    assert.deepEqual(await harness.poll('new_issue', { inputs: { credential: 'cred-1', owner: 'a', repo: 'b' } }), { items: [], cursor: 3 });

    const { items, cursor } = await harness.poll('new_issue', { inputs: { credential: 'cred-1', owner: 'a', repo: 'b' }, cursor: 1 });
    assert.deepEqual(items.map((item) => item.number), [2, 3]);
    assert.equal(cursor, 3);
});
