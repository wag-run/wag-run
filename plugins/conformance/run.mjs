#!/usr/bin/env node
// The host conformance suite. Starts the host once per case, speaks the
// JSON-RPC protocol to it, answers its ctx calls from the case's script, and
// checks the outcome.
//
//   node plugins/conformance/run.mjs
//   WAG_PLUGIN_HOST_COMMAND='["./my-host", "--bundle", "{bundle}"]' node plugins/conformance/run.mjs
//
// The default command is the Node host as the PHP worker starts it: an empty
// environment, and reads limited to the host's folder and the one bundle.

import { spawn } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { createInterface } from 'node:readline';
import { isDeepStrictEqual } from 'node:util';

const here = dirname(fileURLToPath(import.meta.url));
const hostDir = resolve(here, '..', 'host');
const suite = JSON.parse(readFileSync(join(here, 'cases.json'), 'utf8'));
const only = process.argv[2];

function command(bundle) {
    if (process.env.WAG_PLUGIN_HOST_COMMAND) {
        return JSON.parse(process.env.WAG_PLUGIN_HOST_COMMAND).map((part) => part.replaceAll('{bundle}', bundle).replaceAll('{hostDir}', hostDir));
    }

    return [process.execPath, '--no-node-snapshot', '--permission', `--allow-fs-read=${hostDir}`, `--allow-fs-read=${bundle}`, '--allow-addons', join(hostDir, 'plugin-host.mjs')];
}

function matches(expected, actual, path = '') {
    if (expected && typeof expected === 'object' && !Array.isArray(expected)) {
        if ('$matches' in expected) {
            return typeof actual === 'string' && new RegExp(expected.$matches).test(actual) ? null : `${path}: ${JSON.stringify(actual)} does not match /${expected.$matches}/`;
        }

        if ('$subsetOf' in expected) {
            const allowed = new Set(suite[expected.$subsetOf]);
            const extra = (actual ?? []).filter((item) => !allowed.has(item));
            return extra.length === 0 ? null : `${path}: unexpected ${JSON.stringify(extra)}`;
        }

        if (!actual || typeof actual !== 'object') {
            return `${path}: expected an object, got ${JSON.stringify(actual)}`;
        }

        for (const [key, value] of Object.entries(expected)) {
            const problem = matches(value, actual[key], `${path}.${key}`);
            if (problem) return problem;
        }

        return null;
    }

    return isDeepStrictEqual(expected, actual) ? null : `${path}: expected ${JSON.stringify(expected)}, got ${JSON.stringify(actual)}`;
}

function runCase(testCase) {
    const bundle = join(here, 'fixtures', `${testCase.fixture}.mjs`);
    const [binary, ...args] = command(bundle);
    const child = spawn(binary, args, { env: {}, stdio: ['pipe', 'pipe', 'pipe'] });
    const calls = [];
    const answers = [...(testCase.answers ?? [])];
    const held = [];
    const started = Date.now();

    return new Promise((done) => {
        const timer = setTimeout(() => { child.kill('SIGKILL'); done({ problem: 'the host did not answer in time' }); }, testCase.withinMs ?? 15000);
        const write = (message) => child.stdin.write(`${JSON.stringify({ jsonrpc: '2.0', ...message })}\n`);
        let stderr = '';

        child.stderr.on('data', (chunk) => { stderr += chunk; });
        child.on('error', (error) => { clearTimeout(timer); done({ problem: `could not start the host: ${error.message}` }); });

        createInterface({ input: child.stdout }).on('line', (line) => {
            const message = JSON.parse(line);

            if (message.method) {
                calls.push({ method: message.method, params: message.params });
                const index = answers.findIndex((answer) => answer.method === message.method && (!answer.match || !matches(answer.match, message.params)));
                const answer = index === -1 ? { error: { code: -32601, message: 'No scripted answer.' } } : answers.splice(index, 1)[0];
                const reply = { id: message.id, ...(answer.error ? { error: answer.error } : { result: answer.result }) };

                if (testCase.answerInReverse) {
                    held.push(reply);
                    if (held.length === (testCase.answers ?? []).length) held.reverse().forEach(write);
                } else {
                    write(reply);
                }

                return;
            }

            clearTimeout(timer);
            child.kill();
            done({ message, calls, elapsed: Date.now() - started, stderr });
        });

        write({
            id: 1,
            method: 'invoke',
            params: {
                protocol: testCase.protocol ?? 1,
                sdk: testCase.sdk ?? '1',
                bundle: testCase.bundleOverride ? resolve(here, testCase.bundleOverride) : bundle,
                target: { kind: testCase.target[0], key: testCase.target[1] },
                call: testCase.call ?? 'execute',
                args: testCase.args ?? {},
                limits: { timeoutMs: 5000, memoryMb: 64, ...testCase.limits },
            },
        });
    });
}

let failed = 0;
const cases = suite.cases.filter((testCase) => !only || testCase.name.includes(only));

for (const testCase of cases) {
    const outcome = await runCase(testCase);
    let problem = outcome.problem ?? null;

    if (!problem) {
        const { expect } = testCase;
        const { message } = outcome;

        if (expect.error) {
            problem = message.error ? matches(expect.error, { ...message.error, kind: message.error.data?.kind }, 'error') : `expected an error, got ${JSON.stringify(message.result).slice(0, 300)}`;
        } else if (message.error) {
            problem = `unexpected error: ${JSON.stringify(message.error)}`;
        } else {
            problem = ('value' in expect ? matches(expect.value, message.result.value, 'value') : null)
                ?? (expect.logs ? matches(expect.logs, message.result.logs, 'logs') : null);
        }

        problem ??= expect.calls ? matches(expect.calls, outcome.calls, 'calls') : null;
    }

    failed += problem ? 1 : 0;
    console.log(`${problem ? '✗' : '✓'} ${testCase.name}${problem ? `\n    ${problem}` : ''}`);
}

console.log(`\n${cases.length - failed} passed, ${failed} failed.`);
process.exit(failed === 0 ? 0 : 1);
