<?php

namespace App\Engine\Plugins;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs a plugin step in a Node child process (plugins/host/plugin-host.mjs)
 * that puts the plugin in its own isolated-vm isolate. Besides what every
 * {@see ProcessHost} gets, Node's permission model lets it read only the
 * host's folder and this plugin's bundle, and refuses writes, child
 * processes, and workers.
 */
class NodeProcessHost extends ProcessHost
{
    protected function command(string $bundle): array
    {
        $host = $this->workingDirectory();

        return [
            self::nodeBinary(),
            '--no-node-snapshot',
            '--permission',
            "--allow-fs-read={$host}",
            "--allow-fs-read={$bundle}",
            '--allow-addons',
            '--disallow-code-generation-from-strings',
            '--max-old-space-size=256',
            '--no-warnings',
            "{$host}/plugin-host.mjs",
        ];
    }

    /**
     * The Node binary's absolute path: the child gets no PATH to find it by.
     */
    public static function nodeBinary(): string
    {
        $node = (string) config('workflows.plugins.node');

        return str_contains($node, '/') ? $node : ((new ExecutableFinder)->find($node) ?? $node);
    }

    /**
     * Whether this machine can run plugins: Node 24 or newer, and the host's
     * isolated-vm installed.
     */
    public static function available(): bool
    {
        $host = rtrim((string) config('workflows.plugins.host'), '/');

        if (! is_file("{$host}/plugin-host.mjs") || ! is_dir("{$host}/node_modules/isolated-vm")) {
            return false;
        }

        $process = new Process([self::nodeBinary(), '-p', 'process.versions.node']);
        $process->run();

        return $process->isSuccessful() && (int) explode('.', trim($process->getOutput()))[0] >= 24;
    }

    protected function workingDirectory(): string
    {
        return rtrim((string) (realpath((string) config('workflows.plugins.host')) ?: config('workflows.plugins.host')), '/');
    }
}
