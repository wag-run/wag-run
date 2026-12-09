<?php

namespace App\Engine\Plugins;

use Closure;

/**
 * Runs one entry point of a plugin in a sandbox. The host never gives the
 * plugin anything but the arguments and ctx: every ctx call (such as
 * ctx.http) comes back to PHP through $answer, so credentials and the
 * database stay on this side.
 *
 * The Go host ({@see GoProcessHost}) implements it and passes the host
 * conformance suite (plugins/conformance); a host in a Laravel Rust binary
 * using deno_core could implement the same contract and pass the same suite.
 */
interface PluginHost
{
    /**
     * @param  'node'|'trigger'  $kind
     * @param  'execute'|'poll'|'subscribe'|'unsubscribe'|'receive'  $call
     * @param  array<string, mixed>  $args  ctx data: inputs, state, resumption, step, and a poll's cursor
     * @param  Closure(string, array<string, mixed>): array{result?: mixed, error?: array{code: int, message: string, data?: array<string, mixed>}}  $answer  answers one ctx call
     * @param  array{timeout_ms?: int, memory_mb?: int}  $limits
     * @return array{value: mixed, logs: list<array{level: string, message: string}>}
     *
     * @throws PluginFailure
     */
    public function invoke(InstalledPlugin $plugin, string $kind, string $key, string $call, array $args, Closure $answer, array $limits = []): array;

    /**
     * Whether this machine can run plugins with this host.
     */
    public static function available(): bool;
}
