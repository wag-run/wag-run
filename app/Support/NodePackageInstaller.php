<?php

namespace App\Support;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use RuntimeException;

/**
 * Installs the node packages a self-hosted install lists in its environment.
 *
 * The app's own code is read-only in the image, so the packages go into the
 * storage volume as a Composer project of their own. That project is told
 * every package the app already ships is provided, so Composer downloads
 * only the listed packages and whatever else they need.
 */
class NodePackageInstaller
{
    public const NAME_PATTERN = '/^[a-z0-9]([_.-]?[a-z0-9]+)*\/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$/';

    public const CONSTRAINT_PATTERN = '/^[A-Za-z0-9.^~*<>=|,@ -]+$/';

    public function __construct(protected Filesystem $files) {}

    /**
     * Where the packages are installed.
     */
    public function path(): string
    {
        return (string) config('workflows.node_packages.path');
    }

    /**
     * The packages asked for, as name => version constraint.
     *
     * @return array<string, string>
     *
     * @throws InvalidArgumentException when an entry isn't a package name with an optional constraint
     */
    public function wanted(): array
    {
        $wanted = [];

        foreach (preg_split('/[\s,]+/', (string) config('workflows.node_packages.install'), flags: PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
            [$name, $constraint] = array_pad(explode(':', $entry, 2), 2, '*');

            if (! preg_match(self::NAME_PATTERN, $name) || ! preg_match(self::CONSTRAINT_PATTERN, $constraint)) {
                throw new InvalidArgumentException("[{$entry}] is not a package name, such as acme/wag-nodes or acme/wag-nodes:^1.0.");
            }

            $wanted[$name] = $constraint;
        }

        ksort($wanted);

        return $wanted;
    }

    /**
     * The Git repositories to look for packages in, besides Packagist.
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException when an entry isn't an https or ssh address
     */
    public function repositories(): array
    {
        $repositories = preg_split('/[\s,]+/', (string) config('workflows.node_packages.repositories'), flags: PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($repositories as $repository) {
            if (! preg_match('/^(https:\/\/|git@|ssh:\/\/)[^\s]+$/', $repository)) {
                throw new InvalidArgumentException("[{$repository}] is not a Git repository address.");
            }
        }

        return $repositories;
    }

    /**
     * Every package the app's own vendor folder holds or stands in for,
     * as name => version.
     *
     * @return array<string, string>
     */
    public function shipped(): array
    {
        $installed = require base_path('vendor/composer/installed.php');
        $shipped = [];

        foreach ($installed['versions'] as $name => $package) {
            $version = $package['pretty_version'] ?? $package['replaced'][0] ?? $package['provided'][0] ?? null;

            if ($name !== $installed['root']['name'] && is_string($version)) {
                $shipped[$name] = $version;
            }
        }

        ksort($shipped);

        return $shipped;
    }

    /**
     * The composer.json of the project the packages are installed into.
     *
     * @param  array<string, string>  $wanted
     * @param  list<string>  $repositories
     * @param  array<string, string>  $shipped
     * @return array<string, mixed>
     */
    public function manifest(array $wanted, array $repositories, array $shipped): array
    {
        return [
            'name' => 'wag-run/installed-node-packages',
            'description' => 'Written by wag.run from WAG_NODE_PACKAGES. Changes made here are overwritten.',
            'version' => '1.0.0',
            'require' => $wanted,
            'replace' => array_diff_key($shipped, $wanted),
            'repositories' => array_map(fn (string $url) => ['type' => 'vcs', 'url' => $url], $repositories),
            'config' => ['allow-plugins' => false, 'platform' => ['php' => PHP_VERSION]],
            'minimum-stability' => 'stable',
        ];
    }

    /**
     * Changes whenever the packages asked for, or what the app ships,
     * changes, so an unchanged restart installs nothing.
     *
     * @param  array<string, mixed>  $manifest
     */
    public function fingerprint(array $manifest): string
    {
        return hash('sha256', (string) json_encode($manifest));
    }

    /**
     * Make the storage volume hold exactly the packages asked for.
     *
     * @return string what happened: "unchanged", "removed", or "installed"
     *
     * @throws InvalidArgumentException when the list can't be read
     * @throws RuntimeException when Composer fails; what was installed before is left as it was
     */
    public function install(): string
    {
        $path = $this->path();
        $wanted = $this->wanted();

        if ($wanted === []) {
            if (! $this->files->isDirectory($path)) {
                return 'unchanged';
            }

            $this->files->deleteDirectory($path);

            return 'removed';
        }

        $manifest = $this->manifest($wanted, $this->repositories(), $this->shipped());
        $fingerprint = $this->fingerprint($manifest);

        if ($this->files->exists("{$path}/vendor/autoload.php") && $this->files->exists("{$path}/.fingerprint") && $this->files->get("{$path}/.fingerprint") === $fingerprint) {
            return 'unchanged';
        }

        // Built beside the live folder and swapped in only once Composer has
        // finished, so a failed install leaves the last good one in place.
        $next = "{$path}-next";
        $this->files->deleteDirectory($next);
        $this->files->ensureDirectoryExists($next);
        $this->files->put("{$next}/composer.json", (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $result = Process::path($next)->timeout(600)->run([
            'composer', 'update', '--no-dev', '--no-plugins', '--no-scripts', '--no-interaction', '--no-progress', '--optimize-autoloader',
        ]);

        if ($result->failed()) {
            $this->files->deleteDirectory($next);

            throw new RuntimeException(trim($result->errorOutput() ?: $result->output()));
        }

        $this->files->put("{$next}/.fingerprint", $fingerprint);
        $this->files->deleteDirectory($path);
        $this->files->move($next, $path);

        return 'installed';
    }
}
