#!/usr/bin/env node
// wag-plugin build [entry]  bundles a plugin with esbuild into dist/index.mjs
//                           and writes wag.json beside package.json.

import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { resolve, join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { buildManifest } from '../src/manifest.js';

const [command = 'build', entry = 'src/index.ts'] = process.argv.slice(2);

if (command !== 'build') {
    console.error(`Unknown command "${command}". Usage: wag-plugin build [entry]`);
    process.exit(1);
}

const root = process.cwd();
const pkg = JSON.parse(readFileSync(join(root, 'package.json'), 'utf8'));
const outfile = join(root, 'dist', 'index.mjs');
const { build } = await import('esbuild');

mkdirSync(join(root, 'dist'), { recursive: true });

// One self-contained ES module for a neutral platform: no Node built-ins,
// no imports left for the host to resolve.
await build({
    entryPoints: [resolve(root, entry)],
    outfile,
    bundle: true,
    format: 'esm',
    platform: 'neutral',
    target: 'es2023',
    mainFields: ['module', 'main'],
    legalComments: 'none',
    logLevel: 'warning',
});

const plugin = (await import(`${pathToFileURL(outfile).href}?t=${Date.now()}`)).default;
const manifest = buildManifest(plugin, pkg, 'dist/index.mjs');

writeFileSync(join(root, 'wag.json'), `${JSON.stringify(manifest, null, 4)}\n`);
console.log(`Built ${pkg.name}@${pkg.version}: ${manifest.nodes.length} nodes, ${manifest.triggers.length} triggers.`);
