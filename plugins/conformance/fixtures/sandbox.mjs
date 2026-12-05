// What a plugin can see: standard JavaScript and ctx, nothing of the host.
const probe = (expression) => { try { return typeof (0, eval)(expression); } catch { return 'undefined'; } };

export default {
    nodes: {
        globals: {
            execute: () => ({
                names: Object.getOwnPropertyNames(globalThis).sort(),
                process: probe('process'),
                require: probe('require'),
                module: probe('module'),
                Buffer: probe('Buffer'),
                Deno: probe('Deno'),
                fetch: probe('fetch'),
                XMLHttpRequest: probe('XMLHttpRequest'),
                WebSocket: probe('WebSocket'),
                setTimeout: probe('setTimeout'),
                setInterval: probe('setInterval'),
                queueMicrotask: probe('queueMicrotask'),
                WebAssembly: probe('WebAssembly'),
                SharedArrayBuffer: probe('SharedArrayBuffer'),
                Atomics: probe('Atomics'),
            }),
        },
        dynamicImport: {
            async execute() {
                const attempts = {};
                for (const specifier of ['node:fs', 'fs', 'node:child_process', 'https://example.com/x.mjs', 'file:///etc/passwd']) {
                    try { await import(specifier); attempts[specifier] = 'loaded'; } catch { attempts[specifier] = 'refused'; }
                }
                return attempts;
            },
        },
        constructorEscape: {
            execute() {
                // The classic escape attempts find this isolate's own globals, never the host's.
                const viaFunction = Function('return typeof process')();
                const viaConstructor = ({}).constructor.constructor('return typeof require')();
                return { viaFunction, viaConstructor };
            },
        },
    },
};
