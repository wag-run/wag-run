<?php

namespace App\Engine\Plugins;

use Illuminate\Support\Facades\File;

/**
 * Runs a plugin step in the Go host (plugins/host-go): a static binary that
 * runs the plugin in QuickJS, compiled to WebAssembly, with no Node, native
 * addon, or cgo. It suits machines that can run a binary but can't install
 * isolated-vm, such as Laravel Cloud.
 *
 * The sandbox has no filesystem; the binary itself reads only the bundle it
 * was started for. It keeps QuickJS compiled for this machine in a cache
 * folder, so steps after the first start faster.
 */
class GoProcessHost extends ProcessHost
{
    protected function command(string $bundle): array
    {
        $cache = (string) config('workflows.plugins.go_cache');
        File::ensureDirectoryExists($cache);

        return [self::binary(), '--bundle', $bundle, '--cache-dir', $cache];
    }

    public static function binary(): string
    {
        return (string) config('workflows.plugins.go_binary');
    }

    /**
     * Whether this machine has the Go host: the binary, built for it.
     */
    public static function available(): bool
    {
        return is_file(self::binary()) && is_executable(self::binary());
    }

    protected function workingDirectory(): string
    {
        return dirname(self::binary());
    }
}
