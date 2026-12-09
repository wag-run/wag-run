// Builds wag.json from a plugin's default export and its package.json. The
// manifest is all the editor reads: node definitions, credential types, and
// the permissions an admin approves when installing.

import { SDK_VERSION } from './index.js';

export const MANIFEST_VERSION = 1;

const strip = ({ execute, poll, subscribe, unsubscribe, receive, $wag, ...rest }) => rest;

/**
 * @param {import('./index').Plugin} plugin
 * @param {{ name: string, version: string }} pkg
 * @param {string} main  the bundle's path inside the package
 */
export function buildManifest(plugin, pkg, main = 'dist/index.mjs') {
    if (plugin?.$wag !== 'plugin') {
        throw new Error('The default export must be definePlugin(...).');
    }

    const credentials = Object.values(plugin.credentials).map((credential) => ({
        key: credential.key,
        label: credential.label,
        description: credential.description ?? '',
        kind: credential.kind,
        fields: credential.fields ?? [],
        authenticate: credential.authenticate,
        ...(credential.kind === 'oauth2' ? {
            authorize_url: credential.authorizeUrl,
            token_url: credential.tokenUrl,
            scopes: credential.scopes ?? [],
            authorize_parameters: credential.authorizeParameters ?? {},
        } : {}),
    }));

    const nodes = Object.values(plugin.nodes).map((node) => {
        const { key, label, description, icon, category, inputs, outputs, timeout } = strip(node);

        return { key, label, description, icon, category: category ?? null, inputs, outputs, timeout: timeout ?? null };
    });

    const triggers = Object.values(plugin.triggers).map((trigger) => {
        const { key, label, description, icon, category, inputs, outputs, pollEvery, signature } = strip(trigger);
        const polls = typeof trigger.poll === 'function';

        return {
            key, label, description, icon, category: category ?? null, inputs, outputs,
            listens_by: polls ? 'poll' : 'webhook',
            poll_every: polls ? pollEvery : null,
            signature: polls ? null : (signature ?? { scheme: 'none' }),
        };
    });

    return {
        manifest: MANIFEST_VERSION,
        name: pkg.name,
        version: pkg.version,
        label: plugin.label,
        description: plugin.description,
        sdk: SDK_VERSION,
        main,
        permissions: {
            hosts: [...new Set(plugin.hosts)].sort(),
            credential_types: [...new Set([...credentials.map((c) => c.key), ...plugin.credentialTypes])].sort(),
        },
        credentials,
        nodes,
        triggers,
    };
}
