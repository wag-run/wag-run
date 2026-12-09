// @wag-run/sdk: define wag nodes and triggers in TypeScript or JavaScript.
//
// A plugin is one ES module whose default export is definePlugin(...). The
// build step (wag-plugin build) bundles it with esbuild and writes wag.json,
// the manifest the editor reads node definitions from; plugin code never runs
// to list nodes. At run time a host calls execute(ctx), poll(ctx, cursor) and
// so on in a sandbox where ctx is the only way out.

/** The contract's major version. A host refuses plugins newer than it supports. */
export const SDK_VERSION = '1';

const KEY = /^[a-z][a-z0-9_]*$/;

function assertKey(kind, key) {
    if (typeof key !== 'string' || !KEY.test(key)) {
        throw new Error(`A ${kind} key must be lowercase letters, digits, and underscores, starting with a letter; got "${key}".`);
    }
}

function byKey(kind, list) {
    const out = {};

    for (const item of list) {
        assertKey(kind, item.key);

        if (out[item.key]) {
            throw new Error(`Two ${kind}s share the key "${item.key}".`);
        }

        out[item.key] = item;
    }

    return out;
}

/**
 * @param {import('./index').PluginDefinition} definition
 */
export function definePlugin(definition) {
    return {
        $wag: 'plugin',
        sdk: SDK_VERSION,
        label: definition.label,
        description: definition.description ?? '',
        hosts: [...(definition.hosts ?? [])],
        credentialTypes: [...(definition.credentialTypes ?? [])],
        credentials: byKey('credential', definition.credentials ?? []),
        nodes: byKey('node', definition.nodes ?? []),
        triggers: byKey('trigger', definition.triggers ?? []),
    };
}

/**
 * @param {import('./index').NodeDefinition} definition
 */
export function defineNode(definition) {
    assertKey('node', definition.key);

    if (typeof definition.execute !== 'function') {
        throw new Error(`Node "${definition.key}" needs an execute(ctx) function.`);
    }

    return { $wag: 'node', icon: 'cube', description: '', inputs: [], outputs: [], ...definition };
}

/**
 * @param {import('./index').TriggerDefinition} definition
 */
export function defineTrigger(definition) {
    assertKey('trigger', definition.key);
    const polls = typeof definition.poll === 'function';
    const webhooks = typeof definition.receive === 'function';

    if (polls === webhooks) {
        throw new Error(`Trigger "${definition.key}" needs either poll(ctx, cursor) or receive(ctx), not both.`);
    }

    if (webhooks && (typeof definition.subscribe !== 'function' || typeof definition.unsubscribe !== 'function')) {
        throw new Error(`Webhook trigger "${definition.key}" needs subscribe(ctx) and unsubscribe(ctx).`);
    }

    return { $wag: 'trigger', icon: 'bolt', description: '', inputs: [], outputs: [], pollEvery: 300, ...definition };
}

function makeField(type, defaults = {}) {
    return (name, label, options = {}) => ({
        name,
        label,
        type,
        required: options.required ?? false,
        default: options.default ?? null,
        description: options.description ?? null,
        templated: options.templated ?? defaults.templated ?? false,
        options: options.options ?? {},
        credential_types: options.credentialTypes ?? [],
        fields: options.fields ?? [],
        visible_when: options.visibleWhen ?? {},
        json_when: options.jsonWhen ?? {},
        options_when: options.optionsWhen ?? {},
        fold_rows: options.foldRows ?? false,
        add_label: options.addLabel ?? null,
    });
}

/**
 * Node inputs. They mirror the host's field types; templated fields arrive
 * in ctx.inputs with placeholders already resolved.
 */
export const field = {
    text: makeField('text', { templated: true }),
    textarea: makeField('textarea', { templated: true }),
    number: makeField('number'),
    boolean: makeField('boolean'),
    select: makeField('select'),
    json: makeField('json', { templated: true }),
    list: makeField('list'),
    keyValue: makeField('key_value', { templated: true }),
    credential: makeField('credential'),
    duration: makeField('duration'),
    cron: makeField('cron'),
    timezone: makeField('timezone'),
};

function makeOutput(type) {
    return (name, label, options = {}) => ({
        name,
        label,
        type,
        description: options.description ?? null,
        children: options.children ?? [],
    });
}

/** Node outputs, as the data picker lists them. */
export const output = {
    string: makeOutput('string'),
    number: makeOutput('number'),
    boolean: makeOutput('boolean'),
    object: makeOutput('object'),
    array: makeOutput('array'),
    file: makeOutput('file'),
    any: makeOutput('any'),
};

/** How the host authenticates a request made with a credential. */
export const auth = {
    header: (name, value) => ({ type: 'header', name, value }),
    bearer: (field = 'token') => ({ type: 'header', name: 'Authorization', value: `Bearer {{${field}}}` }),
    query: (name, value) => ({ type: 'query', name, value }),
    basic: (username = 'username', password = 'password') => ({ type: 'basic', username: `{{${username}}}`, password: `{{${password}}}` }),
    /** A request-signing scheme built into the host, such as "aws_sigv4". */
    scheme: (name, settings = {}) => ({ type: 'scheme', name, settings }),
};

/** The fields of a credential type, which the host stores encrypted. */
export const credentialField = {
    text: (name, label, options = {}) => ({ name, label, type: 'text', secret: false, required: options.required ?? true, default: options.default ?? null, help: options.help ?? null }),
    secret: (name, label, options = {}) => ({ name, label, type: 'text', secret: true, required: options.required ?? true, default: null, help: options.help ?? null }),
    url: (name, label, options = {}) => ({ name, label, type: 'url', secret: false, required: options.required ?? false, default: options.default ?? null, help: options.help ?? null }),
};

/**
 * A credential type people fill in, such as an API token.
 *
 * @param {import('./index').CredentialDefinition} definition
 */
export function defineCredential(definition) {
    assertKey('credential', definition.key);

    return { kind: 'fields', description: '', ...definition };
}

/**
 * A credential type wag connects with OAuth 2, through an "OAuth app"
 * credential holding the client ID and secret. wag runs the flow, stores the
 * tokens and refreshes them; the plugin never sees them.
 *
 * @param {import('./index').OAuthCredentialDefinition} definition
 */
export function defineOAuthCredential(definition) {
    assertKey('credential', definition.key);

    return { kind: 'oauth2', description: '', fields: [], scopes: [], authenticate: auth.bearer('access_token'), ...definition };
}
