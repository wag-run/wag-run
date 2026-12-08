// A local stand-in for the wag host, for plugin authors' tests under Node.
// It builds ctx the way a host does: inputs and results round-trip through
// JSON, ctx.http checks the plugin's declared hosts and adds a credential's
// authentication from its declared type, and fetch is yours to replace with
// a mock. It does not sandbox: the host conformance suite covers that.

const result = (kind, fields) => ({ $wag: 'result', kind, ...fields });

const json = (value) => (value === undefined ? null : JSON.parse(JSON.stringify(value, (key, item) => {
    if (typeof item === 'bigint') throw new TypeError('BigInt values cannot cross the host boundary; use strings.');
    return item;
})));

/** Whether host is allowed by patterns such as "api.example.com" or "*.example.com". */
export function hostAllowed(patterns, host) {
    host = host.toLowerCase();

    return patterns.some((pattern) => {
        pattern = pattern.toLowerCase();

        return pattern.startsWith('*.') ? host.endsWith(pattern.slice(1)) && host.length > pattern.length - 1 : host === pattern;
    });
}

// Built-in credential types a plugin may use, as the harness applies them.
const BUILT_IN = {
    oauth2: { authenticate: { type: 'header', name: 'Authorization', value: 'Bearer {{access_token}}' } },
};

const fill = (template, config) => String(template).replace(/\{\{\s*([a-z0-9_]+)\s*\}\}/gi, (_, name) => String(config[name] ?? ''));

/** Apply a declared authentication to a URL and headers, as the host does. */
export function authenticate(authentication, config, url, headers) {
    switch (authentication?.type) {
        case 'header':
            headers[authentication.name.toLowerCase()] = fill(authentication.value, config);
            break;
        case 'query':
            url.searchParams.set(authentication.name, fill(authentication.value, config));
            break;
        case 'basic':
            headers.authorization = `Basic ${btoa(`${fill(authentication.username, config)}:${fill(authentication.password, config)}`)}`;
            break;
        default:
            throw new Error(`The local harness cannot apply "${authentication?.type}" authentication.`);
    }
}

/**
 * @param {import('./index').Plugin} plugin
 * Credentials are keyed by id. An oauth2 credential's config holds its access_token.
 *
 * @param {{ credentials?: Record<string, { type: string, config: Record<string, string> }>, fetch?: typeof fetch }} options
 */
export function createHarness(plugin, options = {}) {
    const credentials = options.credentials ?? {};
    const doFetch = options.fetch ?? globalThis.fetch;
    const requests = [];

    const http = {
        async request(request) {
            const url = new URL(request.url);

            for (const [name, value] of Object.entries(request.query ?? {})) {
                url.searchParams.set(name, String(value));
            }

            if (url.protocol !== 'https:' && url.protocol !== 'http:') {
                throw Object.assign(new Error(`Only HTTP and HTTPS are allowed, not ${url.protocol}`), { code: 'http_refused' });
            }

            if (!hostAllowed(plugin.hosts, url.hostname)) {
                throw Object.assign(new Error(`The plugin may not reach ${url.hostname}.`), { code: 'host_not_allowed' });
            }

            const headers = Object.fromEntries(Object.entries(request.headers ?? {}).map(([k, v]) => [k.toLowerCase(), String(v)]));
            let body;

            if (request.body !== undefined && request.body !== null) {
                body = typeof request.body === 'string' ? request.body : JSON.stringify(request.body);
                headers['content-type'] ??= typeof request.body === 'string' ? 'text/plain' : 'application/json';
            }

            if (request.credential) {
                const credential = credentials[request.credential];

                if (!credential) {
                    throw Object.assign(new Error('That credential is not one of this step\'s inputs.'), { code: 'credential_not_allowed' });
                }

                const type = plugin.credentials[credential.type]
                    ?? (plugin.credentialTypes.includes(credential.type) ? BUILT_IN[credential.type] : undefined);

                if (!type) {
                    throw Object.assign(new Error(`The plugin declares no credential type "${credential.type}".`), { code: 'credential_not_allowed' });
                }

                authenticate(type.authenticate, credential.config, url, headers);
            }

            requests.push({ method: request.method ?? 'GET', url: url.toString(), headers, body });
            const response = await doFetch(url.toString(), { method: request.method ?? 'GET', headers, body });
            const text = await response.text();
            const contentType = response.headers.get('content-type') ?? '';
            let parsed = text;

            if (contentType.includes('json')) {
                try { parsed = JSON.parse(text); } catch { /* keep the text */ }
            }

            return json({ status: response.status, ok: response.ok, headers: Object.fromEntries([...response.headers].map(([k, v]) => [k.toLowerCase(), v])), body: parsed });
        },
    };

    const context = (args) => Object.freeze({
        inputs: Object.freeze(json(args.inputs ?? {})),
        state: json(args.state ?? null),
        resumption: json(args.resumption ?? null),
        step: Object.freeze({ attempt: args.attempt ?? 1 }),
        http,
        complete: (output = null, port = 'main') => result('complete', { output, port }),
        fail: (message, opts = {}) => result('fail', { message: String(message), retryable: opts.retryable !== false, output: opts.output ?? null }),
        wait: (opts = {}) => result('wait', { until: opts.until ?? null, forResponse: opts.forResponse === true, timeout: opts.timeout ?? null, state: opts.state ?? {} }),
    });

    return {
        /** Every request ctx.http sent, after authentication. */
        requests,

        /** Run a node; a plain return value completes with it, as on the host. */
        async execute(key, args = {}) {
            const node = plugin.nodes[key] ?? (() => { throw new Error(`No node "${key}".`); })();
            const value = json(await node.execute(context(args)));

            return value?.$wag === 'result' ? value : result('complete', { output: value, port: 'main' });
        },

        async poll(key, args = {}) {
            const trigger = plugin.triggers[key] ?? (() => { throw new Error(`No trigger "${key}".`); })();

            return json(await trigger.poll(context(args), json(args.cursor ?? null)));
        },
    };
}
