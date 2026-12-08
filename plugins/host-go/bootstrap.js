// Runs in the QuickJS runtime before the plugin's module. It installs the
// console, strips globals outside the allowlist (QuickJS's std, os, timers,
// and print included), and returns what the Go host calls: start() runs one
// of the plugin's entry points with a fresh ctx, and deliver() hands it PHP's
// answer to a ctx call.
//
// It matches the Node host's bootstrap (plugins/host/plugin-host.mjs), with
// ctx calls sent through __wagSend and the outcome through __wagDone.
(function (hostSend, hostDone) {
    'use strict';

    const allowed = new Set([
        'globalThis', 'Infinity', 'NaN', 'undefined', 'eval', 'isFinite', 'isNaN', 'parseFloat', 'parseInt',
        'decodeURI', 'decodeURIComponent', 'encodeURI', 'encodeURIComponent', 'escape', 'unescape',
        'AggregateError', 'Array', 'ArrayBuffer', 'BigInt', 'BigInt64Array', 'BigUint64Array', 'Boolean', 'DataView',
        'Date', 'Error', 'EvalError', 'FinalizationRegistry', 'Float16Array', 'Float32Array', 'Float64Array', 'Function',
        'Int8Array', 'Int16Array', 'Int32Array', 'Intl', 'Iterator', 'JSON', 'Map', 'Math', 'Number', 'Object', 'Promise',
        'Proxy', 'RangeError', 'ReferenceError', 'Reflect', 'RegExp', 'Set', 'String', 'Symbol', 'SyntaxError', 'TypeError',
        'Uint8Array', 'Uint8ClampedArray', 'Uint16Array', 'Uint32Array', 'URIError', 'WeakMap', 'WeakRef', 'WeakSet',
        'SuppressedError', 'DisposableStack', 'AsyncDisposableStack', 'console',
    ]);
    const ctxMethods = new Set(['http.request']);
    const logs = [];
    const pending = new Map();

    const format = (values) => values.map((value) => {
        if (typeof value === 'string') return value;
        try { return JSON.stringify(value); } catch { return String(value); }
    }).join(' ');

    const console = {};
    for (const level of ['log', 'info', 'warn', 'error', 'debug']) {
        console[level] = (...values) => {
            if (logs.length < 200) logs.push({ level, message: format(values).slice(0, 4000) });
        };
    }
    try { delete globalThis.console; } catch {}
    Object.defineProperty(globalThis, 'console', { value: Object.freeze(console), enumerable: false, writable: false, configurable: false });

    for (const name of Object.getOwnPropertyNames(globalThis)) {
        if (!allowed.has(name)) {
            try { delete globalThis[name]; } catch {}
        }
    }

    const call = async (method, params) => {
        const json = ctxMethods.has(method)
            ? await new Promise((resolve) => { pending.set(hostSend(method, JSON.stringify(params ?? null)), resolve); })
            : JSON.stringify({ error: { code: -32601, message: `Unknown ctx function ${method}.` } });
        const answer = JSON.parse(json);

        if (answer.error) {
            const error = new Error(answer.error.message);
            error.code = answer.error.data?.kind ?? answer.error.code;
            throw error;
        }

        return answer.result;
    };

    const deepFreeze = (value) => {
        if (value && typeof value === 'object') {
            Object.values(value).forEach(deepFreeze);
            Object.freeze(value);
        }
        return value;
    };

    const result = (kind, fields) => ({ $wag: 'result', kind, ...fields });

    async function invoke(plugin, kind, key, method, argsJson) {
        logs.length = 0;
        const args = JSON.parse(argsJson);
        const group = kind === 'trigger' ? plugin?.triggers : plugin?.nodes;
        const definition = group?.[key];

        if (!definition || typeof definition[method] !== 'function') {
            return JSON.stringify({ missing: true, logs });
        }

        const ctx = Object.freeze({
            inputs: deepFreeze(args.inputs ?? {}),
            state: deepFreeze(args.state ?? null),
            resumption: deepFreeze(args.resumption ?? null),
            step: deepFreeze(args.step ?? {}),
            http: Object.freeze({
                request: (request) => call('http.request', request),
            }),
            complete: (output = null, port = 'main') => result('complete', { output, port }),
            fail: (message, options = {}) => result('fail', { message: String(message), retryable: options.retryable !== false, output: options.output ?? null }),
            wait: (options = {}) => result('wait', { until: options.until ?? null, forResponse: options.forResponse === true, timeout: options.timeout ?? null, state: options.state ?? {} }),
        });

        const value = method === 'poll'
            ? await definition.poll(ctx, args.cursor ?? null)
            : await definition[method](ctx);

        return JSON.stringify({ value: value === undefined ? null : value, logs }, (name, item) => {
            if (typeof item === 'bigint') throw new TypeError('BigInt values cannot be returned; return large integers as strings');
            return item;
        });
    }

    return Object.freeze({
        start(plugin, kind, key, method, argsJson) {
            invoke(plugin, kind, key, method, argsJson).then(
                (json) => hostDone(json, ''),
                (error) => hostDone('', JSON.stringify({ name: String(error?.name ?? 'Error'), message: String(error?.message ?? error) })),
            );
        },
        deliver(id, json) {
            const resolve = pending.get(id);
            pending.delete(id);
            resolve?.(json);
        },
    });
})(globalThis.__wagSend, globalThis.__wagDone)
