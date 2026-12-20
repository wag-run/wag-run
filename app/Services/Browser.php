<?php

namespace App\Services;

use App\Models\Workspace;
use App\Support\NetworkGuard;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Runs a Browse node's steps in Chrome, through resources/browser/browse.mjs
 * in Node. Chrome is reached at the configured endpoint or started from an
 * executable, and its requests go through a proxy that follows the same
 * internal-address rule as the HTTP call, with the workspace's allowlist.
 */
class Browser
{
    /**
     * Chrome and Chromium names looked for on the PATH, then macOS app paths.
     */
    public const EXECUTABLES = ['chromium', 'chromium-browser', 'google-chrome', 'google-chrome-stable', 'chrome', 'chrome-headless-shell'];

    public const MAC_APPS = [
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
        '/Applications/Chromium.app/Contents/MacOS/Chromium',
    ];

    /**
     * How much longer than the steps' own time limit Node may take to start
     * Chrome and send back the page.
     */
    public const GRACE_SECONDS = 20;

    /**
     * Where Chrome comes from: an endpoint, an executable, or null when
     * there is neither.
     *
     * @return array{endpoint: string}|array{executable: string}|null
     */
    public function source(): ?array
    {
        $endpoint = trim((string) config('workflows.browser.endpoint'));

        if ($endpoint !== '') {
            return ['endpoint' => $endpoint];
        }

        $executable = trim((string) config('workflows.browser.executable'));

        if ($executable !== '') {
            return ['executable' => $executable];
        }

        $finder = new ExecutableFinder;

        foreach (self::EXECUTABLES as $name) {
            if ($path = $finder->find($name)) {
                return ['executable' => $path];
            }
        }

        foreach (self::MAC_APPS as $path) {
            if (is_executable($path)) {
                return ['executable' => $path];
            }
        }

        return null;
    }

    /**
     * Open $url, run the steps, and return what Chrome ended on.
     *
     * @param  list<array<string, mixed>>  $steps
     * @return array{ok: bool, error?: string, step?: int, url?: string, title?: ?string, html?: string, screenshot?: ?string}
     *
     * @throws RuntimeException when no browser is set up or Node fails
     */
    public function run(Workspace $workspace, string $url, array $steps, int $timeoutSeconds, bool $screenshot): array
    {
        $source = $this->source() ?? throw new RuntimeException(__('nodes.browse.no_browser'));

        if (isset($source['endpoint']) && trim((string) config('workflows.browser.proxy_host')) === '') {
            throw new RuntimeException(__('nodes.browse.no_proxy_host'));
        }

        if (! $this->driverInstalled()) {
            throw new RuntimeException(__('nodes.browse.no_driver'));
        }

        $job = [
            ...$source,
            'url' => $url,
            'steps' => $steps,
            'timeoutMs' => $timeoutSeconds * 1000,
            'screenshot' => $screenshot,
            'sandbox' => (bool) config('workflows.browser.sandbox'),
            'proxyHost' => config('workflows.browser.proxy_host'),
            'internalRanges' => NetworkGuard::internalRanges(),
            'metadataRanges' => NetworkGuard::METADATA_RANGES,
            'allowlist' => $workspace->addressAllowlist()->entries,
        ];

        $result = Process::path(base_path())
            ->timeout($timeoutSeconds + self::GRACE_SECONDS)
            ->input((string) json_encode($job))
            ->run([(string) config('workflows.browser.node'), resource_path('browser/browse.mjs')]);

        $output = json_decode($result->output(), true);

        if (! is_array($output) || ! isset($output['ok'])) {
            $error = trim($result->errorOutput()) ?: trim($result->output());

            throw new RuntimeException(__('nodes.browse.browser_failed', ['message' => static::errorLine($error) ?? __('nodes.browse.no_answer')]));
        }

        return $output;
    }

    /**
     * Whether puppeteer-core, which the driver imports, is installed. Node
     * looks for it in the app's node_modules.
     */
    protected function driverInstalled(): bool
    {
        return is_file(base_path('node_modules/puppeteer-core/package.json'));
    }

    /**
     * The line of Node's output that says what went wrong, such as
     * "TypeError: ...", rather than the stack trace's first line, which
     * names a file inside Node.
     */
    public static function errorLine(string $output): ?string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $output)), fn (string $line) => $line !== ''));

        foreach ($lines as $line) {
            if (preg_match('/^[A-Za-z]*Error\b/', $line)) {
                return $line;
            }
        }

        return $lines[0] ?? null;
    }
}
