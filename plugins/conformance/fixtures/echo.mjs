// Contract basics: inputs in, results out, ctx helpers, polling.
export default {
    nodes: {
        echo: { execute: (ctx) => ctx.complete({ inputs: ctx.inputs, state: ctx.state, resumption: ctx.resumption }, 'main') },
        plain: { execute: () => ({ just: 'data' }) },
        nothing: { execute: () => undefined },
        port: { execute: () => ({ $wag: 'result', kind: 'complete', output: 1, port: 'other' }) },
        fail: { execute: (ctx) => ctx.fail('no luck', { retryable: false, output: { why: 'test' } }) },
        wait: { execute: (ctx) => ctx.wait({ until: '2030-01-01T00:00:00Z', state: { step: 2 } }) },
        throws: { async execute() { throw new Error('exploded'); } },
        frozen: {
            execute(ctx) {
                try { ctx.inputs.name = 'changed'; } catch { /* strict mode */ }
                return { name: ctx.inputs.name, frozen: Object.isFrozen(ctx.inputs) };
            },
        },
        counter: { execute: () => ({ count: (globalThis.__count = (globalThis.__count ?? 0) + 1) }) },
        bigint: { execute: () => ({ big: 10n ** 30n }) },
        huge: { execute: () => ({ text: 'x'.repeat(6 * 1024 * 1024) }) },
        logs: { execute: () => { console.log('hello', { a: 1 }); console.error('oops'); return null; } },
    },
    triggers: {
        items: { poll: (ctx, cursor) => ({ items: [{ n: (cursor ?? 0) + 1 }], cursor: (cursor ?? 0) + 1 }) },
    },
};
