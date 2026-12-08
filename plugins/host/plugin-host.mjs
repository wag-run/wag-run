// The Node host for wag plugins.
//
// The PHP queue worker starts one of these for each plugin step, with an
// empty environment and Node's permission model limiting reads to this
// directory and the one plugin bundle. It speaks line-delimited JSON-RPC 2.0
// over stdin and stdout:
//
//   PHP  -> host  {"id":1,"method":"invoke","params":{...}}       one per process
//   host -> PHP   {"id":"c1","method":"http.request","params":{...}}   a ctx call
//   PHP  -> host  {"id":"c1","result":{...}}                      its answer
//   host -> PHP   {"id":1,"result":{"value":...,"logs":[...]}}    and exit
//
// The plugin runs in its own isolated-vm isolate, with standard JavaScript
// only: no Node APIs, no network, no timers. Everything else goes through ctx,
// whose functions are answered by PHP. Nothing in this file depends on Node
// beyond the isolate itself, so another host (deno_core in a Rust binary)
// can implement the same protocol and pass the same conformance suite.

import { readFileSync, existsSync } from 'node:fs';
import { createRequire } from 'node:module';
import { createInterface } from 'node:readline';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

export const PROTOCOL = 1;
export const SDK_MAJOR = 1;

const ERRORS = {
    parse: -32700,
    invalidRequest: -32600,
    methodNotFound: -32601,
    timeout: 1001,
    memoryLimit: 1002,
    pluginError: 1003,
    badBundle: 1004,
    contract: 1005,
    outputTooLarge: 1006,
};

const CTX_METHODS = new Set(['http.request']);
const MAX_OUTPUT_BYTES = 5 * 1024 * 1024;

// Standard ECMAScript globals a plugin may use. Anything else V8 puts on a
// fresh context (WebAssembly, SharedArrayBuffer, Atomics) is removed, so
// plugins behave the same on every host.
const ALLOWED_GLOBALS = [
    'globalThis', 'Infinity', 'NaN', 'undefined', 'eval', 'isFinite', 'isNaN', 'parseFloat', 'parseInt',
    'decodeURI', 'decodeURIComponent', 'encodeURI', 'encodeURIComponent', 'escape', 'unescape',
    'AggregateError', 'Array', 'ArrayBuffer', 'BigInt', 'BigInt64Array', 'BigUint64Array', 'Boolean', 'DataView',
    'Date', 'Error', 'EvalError', 'FinalizationRegistry', 'Float16Array', 'Float32Array', 'Float64Array', 'Function',
    'Int8Array', 'Int16Array', 'Int32Array', 'Intl', 'Iterator', 'JSON', 'Map', 'Math', 'Number', 'Object', 'Promise',
    'Proxy', 'RangeError', 'ReferenceError', 'Reflect', 'RegExp', 'Set', 'String', 'Symbol', 'SyntaxError', 'TypeError',
    'Uint8Array', 'Uint8ClampedArray', 'Uint16Array', 'Uint32Array', 'URIError', 'WeakMap', 'WeakRef', 'WeakSet',
    'SuppressedError', 'DisposableStack', 'AsyncDisposableStack', 'console',
];

/**
 * isolated-vm's compiled addon, loaded from its exact path rather than
 * through node-gyp-build, which probes files (such as /etc/alpine-release)
 * outside this directory.
 */
function loadIsolatedVm() {
    const root = join(dirname(fileURLToPath(import.meta.url)), 'node_modules', 'isolated-vm');
    const folder = join(root, 'prebuilds', `${process.platform}-${process.arch}`);
    const abi = process.versions.modules;
    const candidates = [
        join(folder, `isolated-vm.abi${abi}.glibc.node`),
        join(folder, `isolated-vm.abi${abi}.musl.node`),
        join(folder, `isolated-vm.abi${abi}.node`),
        join(root, 'out', 'isolated_vm.node'),
        join(root, 'build', 'Release', 'isolated_vm.node'),
    ];
    const require = createRequire(import.meta.url);
    const failures = [];

    for (const candidate of candidates) {
        if (!existsSync(candidate)) {
            continue;
        }

        try {
            return require(candidate).ivm;
        } catch (error) {
            failures.push(`${candidate}: ${error.message}`);
        }
    }

    throw new Error(`isolated-vm has no binary for ${process.platform}-${process.arch} (ABI ${abi}). ${failures.join('; ')}`);
}

// Runs inside the isolate, before the plugin's module. It installs the
// console, strips globals outside the allowlist, and returns the function
// the host calls to run one of the plugin's entry points with a fresh ctx.
const BOOTSTRAP = `
const hostCall = $0;
const allowed = new Set(${JSON.stringify(ALLOWED_GLOBALS)});
const logs = [];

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
Object.defineProperty(globalThis, 'console', { value: Object.freeze(console), enumerable: false, writable: false, configurable: false });

for (const name of Object.getOwnPropertyNames(globalThis)) {
    if (!allowed.has(name)) {
        try { delete globalThis[name]; } catch {}
    }
}

const call = async (method, params) => {
    const answer = JSON.parse(await hostCall.apply(undefined, [method, JSON.stringify(params ?? null)], { result: { promise: true, copy: true } }));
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

return async function invoke(plugin, kind, key, method, argsJson) {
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
};
`;

class HostError extends Error {
    constructor(code, kind, message) {
        super(message);
        this.code = code;
        this.kind = kind;
    }
}

function send(message) {
    return new Promise((resolve) => process.stdout.write(`${JSON.stringify({ jsonrpc: '2.0', ...message })}\n`, resolve));
}

function sendError(id, code, kind, message) {
    return send({ id, error: { code, message, data: { kind } } });
}

async function invoke(ivm, params, ctxCall) {
    if (params?.protocol !== PROTOCOL) {
        throw new HostError(ERRORS.contract, 'contract', `This host speaks protocol ${PROTOCOL}, not ${params?.protocol}.`);
    }

    const sdk = Number.parseInt(String(params.sdk ?? ''), 10);

    if (!Number.isInteger(sdk) || sdk > SDK_MAJOR) {
        throw new HostError(ERRORS.contract, 'contract', `The plugin needs SDK ${params.sdk}; this host supports up to ${SDK_MAJOR}.`);
    }

    const timeoutMs = Math.max(1, Math.min(Number(params.limits?.timeoutMs ?? 30000), 15 * 60 * 1000));
    const memoryMb = Math.max(8, Math.min(Number(params.limits?.memoryMb ?? 64), 1024));
    const isolate = new ivm.Isolate({ memoryLimit: memoryMb });
    let timedOut = false;
    let timer;

    const translate = (error) => {
        if (error instanceof HostError) return error;
        if (timedOut) return new HostError(ERRORS.timeout, 'timeout', `The step took longer than ${timeoutMs} ms.`);
        if (isolate.isDisposed || /memory limit|array buffer allocation failed/i.test(String(error?.message))) {
            return new HostError(ERRORS.memoryLimit, 'memory_limit', `The step used more than ${memoryMb} MB of memory.`);
        }
        if (/Script execution timed out/i.test(String(error?.message))) {
            return new HostError(ERRORS.timeout, 'timeout', `The step took longer than ${timeoutMs} ms.`);
        }
        return null;
    };

    const run = async () => {
        let source;

        try {
            source = readFileSync(params.bundle, 'utf8');
        } catch (error) {
            throw new HostError(ERRORS.badBundle, 'bad_bundle', `The plugin bundle could not be read: ${error.message}`);
        }

        const context = await isolate.createContext();
        const hostCall = new ivm.Reference(async (method, json) => {
            if (!CTX_METHODS.has(method)) {
                return JSON.stringify({ error: { code: ERRORS.methodNotFound, message: `Unknown ctx function ${method}.` } });
            }

            return JSON.stringify(await ctxCall(method, JSON.parse(json)));
        });

        const invoker = await context.evalClosure(BOOTSTRAP, [hostCall], {
            result: { reference: true },
            timeout: timeoutMs,
        });

        let module;

        try {
            module = await isolate.compileModule(source, { filename: 'file:///plugin.mjs' });
            await module.instantiate(context, (specifier) => {
                throw new Error(`Plugins are a single bundled module; "${specifier}" cannot be imported.`);
            });
        } catch (error) {
            throw translate(error) ?? new HostError(ERRORS.badBundle, 'bad_bundle', `The plugin bundle could not be loaded: ${error.message}`);
        }

        try {
            await module.evaluate({ timeout: timeoutMs });
        } catch (error) {
            throw translate(error) ?? new HostError(ERRORS.badBundle, 'bad_bundle', `The plugin bundle failed while loading: ${error.message}`);
        }

        const plugin = await module.namespace.get('default', { reference: true });
        let json;

        try {
            json = await invoker.apply(undefined, [plugin.derefInto(), params.target?.kind, params.target?.key, params.call, JSON.stringify(params.args ?? {})], {
                result: { promise: true, copy: true },
                timeout: timeoutMs,
            });
        } catch (error) {
            throw translate(error) ?? new HostError(ERRORS.pluginError, 'plugin_error', String(error?.message ?? error));
        }

        if (Buffer.byteLength(json) > MAX_OUTPUT_BYTES) {
            throw new HostError(ERRORS.outputTooLarge, 'output_too_large', `The step returned more than ${MAX_OUTPUT_BYTES} bytes.`);
        }

        const answer = JSON.parse(json);

        if (answer.missing) {
            throw new HostError(ERRORS.badBundle, 'bad_bundle', `The plugin has no ${params.call}() for ${params.target?.kind} "${params.target?.key}".`);
        }

        return answer;
    };

    const deadline = new Promise((_, reject) => {
        timer = setTimeout(() => {
            timedOut = true;
            reject(new HostError(ERRORS.timeout, 'timeout', `The step took longer than ${timeoutMs} ms.`));
            isolate.dispose();
        }, timeoutMs);
    });

    try {
        return await Promise.race([run(), deadline]);
    } catch (error) {
        throw translate(error) ?? error;
    } finally {
        clearTimeout(timer);

        if (!isolate.isDisposed) {
            isolate.dispose();
        }
    }
}

function main() {
    const lines = createInterface({ input: process.stdin, crlfDelay: Infinity });
    const pending = new Map();
    let calls = 0;
    let started = false;

    const ctxCall = (method, params) => new Promise((resolve) => {
        const id = `c${++calls}`;
        pending.set(id, resolve);
        send({ id, method, params });
    });

    lines.on('line', async (line) => {
        if (line.trim() === '') return;

        let message;

        try {
            message = JSON.parse(line);
        } catch {
            sendError(null, ERRORS.parse, 'parse', 'The message is not JSON.');
            return;
        }

        if (!message.method) {
            const resolve = pending.get(message.id);
            pending.delete(message.id);
            resolve?.(message.error ? { error: message.error } : { result: message.result ?? null });
            return;
        }

        if (message.method !== 'invoke') {
            sendError(message.id ?? null, ERRORS.methodNotFound, 'method_not_found', `Unknown method ${message.method}.`);
            return;
        }

        if (started) {
            sendError(message.id ?? null, ERRORS.invalidRequest, 'invalid_request', 'A host process runs one step.');
            return;
        }

        started = true;
        let ivm;

        try {
            ivm = loadIsolatedVm();
        } catch (error) {
            await sendError(message.id, ERRORS.badBundle, 'host_unavailable', error.message);
            process.exit(0);
        }

        try {
            await send({ id: message.id, result: await invoke(ivm, message.params, ctxCall) });
        } catch (error) {
            const known = error instanceof HostError;
            await sendError(message.id, known ? error.code : ERRORS.pluginError, known ? error.kind : 'plugin_error', String(error?.message ?? error));
        }

        process.exit(0);
    });

    lines.on('close', () => {
        if (!started) process.exit(0);
    });
}

main();
