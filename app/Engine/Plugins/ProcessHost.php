<?php

namespace App\Engine\Plugins;

use Closure;
use JsonException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * Runs a plugin step in a child process, one per step, that speaks
 * line-delimited JSON-RPC 2.0 over stdin and stdout. Every host gets:
 *
 * - an empty environment, so nothing of the worker's configuration
 *   (APP_KEY, database passwords) reaches it;
 * - the step's inputs and nothing else from this process's memory;
 * - its time capped by the step's timeout, and its memory by the step's
 *   limit, which the host enforces.
 *
 * Subclasses say which program to start and whether this machine has it.
 */
abstract class ProcessHost implements PluginHost
{
    public const PROTOCOL = 1;

    /**
     * Seconds the process may outlive the step's own timeout before it is
     * killed, for starting the host and loading the bundle.
     */
    protected const GRACE_SECONDS = 10;

    /**
     * The command that starts the host for one step of $bundle.
     *
     * @return list<string>
     */
    abstract protected function command(string $bundle): array;

    /**
     * The folder the host runs in.
     */
    abstract protected function workingDirectory(): string;

    public function invoke(InstalledPlugin $plugin, string $kind, string $key, string $call, array $args, Closure $answer, array $limits = []): array
    {
        $timeoutMs = (int) ($limits['timeout_ms'] ?? config('workflows.plugins.timeout') * 1000);
        $memoryMb = (int) ($limits['memory_mb'] ?? config('workflows.plugins.memory'));
        $bundle = realpath($plugin->bundlePath());

        if ($bundle === false) {
            throw new PluginFailure(PluginFailure::BAD_BUNDLE, __('plugins.errors.bundle_missing', ['plugin' => $plugin->name()]));
        }

        $input = new InputStream;
        $process = new Process($this->command($bundle), $this->workingDirectory(), $this->emptyEnvironment(), $input, $timeoutMs / 1000 + self::GRACE_SECONDS);

        $send = function (array $message) use ($input): void {
            $input->write(json_encode(['jsonrpc' => '2.0', ...$message], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)."\n");
        };

        try {
            $process->start();
        } catch (\Throwable $e) {
            throw new PluginFailure(PluginFailure::HOST_UNAVAILABLE, __('plugins.errors.host_unavailable', ['message' => $e->getMessage()]));
        }

        $send(['id' => 1, 'method' => 'invoke', 'params' => [
            'protocol' => self::PROTOCOL,
            'sdk' => $plugin->manifest->sdk(),
            'bundle' => $bundle,
            'target' => ['kind' => $kind, 'key' => $key],
            'call' => $call,
            'args' => (object) $args,
            'limits' => ['timeoutMs' => $timeoutMs, 'memoryMb' => $memoryMb],
        ]]);

        $buffer = '';

        try {
            while (true) {
                $process->checkTimeout();
                $buffer .= $process->getIncrementalOutput();

                while (($newline = strpos($buffer, "\n")) !== false) {
                    $line = substr($buffer, 0, $newline);
                    $buffer = substr($buffer, $newline + 1);

                    if (trim($line) === '') {
                        continue;
                    }

                    $message = $this->decode($line);

                    if (isset($message['method'])) {
                        $send(['id' => $message['id'] ?? null, ...$answer((string) $message['method'], (array) ($message['params'] ?? []))]);

                        continue;
                    }

                    if (($message['id'] ?? null) === 1) {
                        return $this->outcome($message);
                    }
                }

                if (! $process->isRunning()) {
                    $buffer .= $process->getIncrementalOutput();

                    if (! str_contains($buffer, "\n")) {
                        throw new PluginFailure(PluginFailure::HOST_UNAVAILABLE, __('plugins.errors.host_stopped', ['message' => trim($process->getErrorOutput()) ?: (string) $process->getExitCode()]));
                    }

                    continue;
                }

                usleep(1000);
            }
        } catch (ProcessTimedOutException) {
            throw new PluginFailure(PluginFailure::TIMEOUT, __('plugins.errors.timeout', ['seconds' => round($timeoutMs / 1000)]));
        } finally {
            $input->close();

            if ($process->isRunning()) {
                $process->stop(0);
            }
        }
    }

    /**
     * Symfony Process always passes the parent's environment on; a variable
     * set to false is left out instead. So every variable this process has
     * is set to false.
     *
     * @return array<string, false>
     */
    protected function emptyEnvironment(): array
    {
        $names = array_keys(getenv() + $_ENV + array_filter($_SERVER, 'is_string'));

        return array_fill_keys(array_map(strval(...), $names), false);
    }

    /**
     * @return array<string, mixed>
     */
    protected function decode(string $line): array
    {
        try {
            $message = json_decode($line, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw new PluginFailure(PluginFailure::HOST_UNAVAILABLE, __('plugins.errors.host_garbled'));
        }

        return is_array($message) ? $message : [];
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array{value: mixed, logs: list<array{level: string, message: string}>}
     */
    protected function outcome(array $message): array
    {
        if (isset($message['error'])) {
            $kind = (string) ($message['error']['data']['kind'] ?? PluginFailure::PLUGIN_ERROR);

            throw new PluginFailure($kind, (string) ($message['error']['message'] ?? ''));
        }

        return [
            'value' => $message['result']['value'] ?? null,
            'logs' => array_values((array) ($message['result']['logs'] ?? [])),
        ];
    }
}
