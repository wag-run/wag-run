<?php

namespace App\Support;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use RuntimeException;

/**
 * Installs the node packages a self-hosted install lists in WAG_CUSTOM_NODES.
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

    /**
     * The Composer package type a node package declares. Anything else
     * listed in WAG_CUSTOM_NODES is refused.
     */
    public const PACKAGE_TYPE = 'wag-node-package';

    public const REPOSITORY_PATTERN = '/^https:\/\/[A-Za-z0-9.-]+(:\d+)?\/[A-Za-z0-9._~\/-]+$/';

    /**
     * The names of the packages the last install() put in place.
     *
     * @var list<string>
     */
    public array $installed = [];

    public function __construct(protected Filesystem $files) {}

    /**
     * Where the packages are installed.
     */
    public function path(): string
    {
        return (string) config('workflows.node_packages.path');
    }

    /**
     * The entries asked for. Each is a Packagist name, or the address of a
     * Git repository whose package name Composer has yet to read.
     *
     * @return list<array{name: string|null, repository: string|null, constraint: string}>
     *
     * @throws InvalidArgumentException when an entry is neither
     */
    public function wanted(): array
    {
        $wanted = [];

        foreach (preg_split('/[\s,]+/', (string) config('workflows.node_packages.install'), flags: PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
            $isAddress = str_contains($entry, '://');
            [$subject, $constraint] = array_pad(explode($isAddress ? '#' : ':', $entry, 2), 2, '*');

            if (! preg_match($isAddress ? self::REPOSITORY_PATTERN : self::NAME_PATTERN, $subject) || ! preg_match(self::CONSTRAINT_PATTERN, $constraint)) {
                throw new InvalidArgumentException("[{$entry}] is not a package name, such as acme/wag-nodes or acme/wag-nodes:^1.0, or the https address of a Git repository.");
            }

            $wanted[$entry] = ['name' => $isAddress ? null : $subject, 'repository' => $isAddress ? $subject : null, 'constraint' => $constraint];
        }

        ksort($wanted);

        return array_values($wanted);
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
     * @param  array<string, string>  $require  package name => version constraint
     * @param  list<string>  $repositories  the Git repositories to look in besides Packagist
     * @param  array<string, string>  $shipped
     * @return array<string, mixed>
     */
    public function manifest(array $require, array $repositories, array $shipped): array
    {
        return [
            'name' => 'wag-run/installed-node-packages',
            'description' => 'Written by wag.run from WAG_CUSTOM_NODES. Changes made here are overwritten.',
            'version' => '1.0.0',
            'require' => $require,
            'replace' => array_diff_key($shipped, $require),
            'repositories' => $this->repositoryEntries($repositories),
            'config' => ['allow-plugins' => false, 'platform' => ['php' => PHP_VERSION], 'github-protocols' => ['https']],
            'minimum-stability' => 'stable',
        ];
    }

    /**
     * Repositories are read with Git over https, not through a host's API,
     * so a public one needs no account and no rate limit applies.
     *
     * @param  list<string>  $repositories
     * @return list<array<string, mixed>>
     */
    protected function repositoryEntries(array $repositories): array
    {
        return array_map(fn (string $url) => ['type' => 'vcs', 'url' => $url, 'no-api' => true], $repositories);
    }

    /**
     * Changes whenever the entries asked for, or what the app ships,
     * change, so an unchanged restart installs nothing and asks nobody.
     *
     * @param  list<array<string, mixed>>  $wanted
     * @param  array<string, string>  $shipped
     */
    public function fingerprint(array $wanted, array $shipped): string
    {
        return hash('sha256', (string) json_encode([$wanted, $shipped]));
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

        $shipped = $this->shipped();
        $fingerprint = $this->fingerprint($wanted, $shipped);

        if ($this->files->exists("{$path}/vendor/autoload.php") && $this->files->exists("{$path}/.fingerprint") && $this->files->get("{$path}/.fingerprint") === $fingerprint) {
            return 'unchanged';
        }

        // Built beside the live folder and swapped in only once Composer has
        // finished, so a failed install leaves the last good one in place.
        $next = "{$path}-next";
        $this->files->deleteDirectory($next);
        $this->files->ensureDirectoryExists($next);

        try {
            $require = [];

            foreach ($wanted as $entry) {
                $require[$entry['name'] ?? $this->packageIn((string) $entry['repository'], $next)] = $entry['constraint'];
            }

            $repositories = array_values(array_filter(array_column($wanted, 'repository')));
            $this->files->put("{$next}/composer.json", (string) json_encode($this->manifest($require, $repositories, $shipped), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            $this->composer($next, ['update', '--no-dev', '--no-scripts', '--no-progress', '--optimize-autoloader']);
            $this->refuseOtherPackages(array_keys($require), $next);
        } catch (RuntimeException $e) {
            $this->files->deleteDirectory($next);

            throw $e;
        }

        $this->files->put("{$next}/.fingerprint", $fingerprint);
        $this->files->deleteDirectory($path);
        $this->files->move($next, $path);
        $this->installed = array_keys($require);

        return 'installed';
    }

    /**
     * Only node packages may be installed this way. The packages they
     * depend on are not checked.
     *
     * @param  list<string>  $names  the packages that were asked for
     *
     * @throws RuntimeException naming the first one that isn't a node package
     */
    protected function refuseOtherPackages(array $names, string $workingPath): void
    {
        $installed = json_decode((string) $this->files->get("{$workingPath}/vendor/composer/installed.json"), true)['packages'] ?? [];
        $types = array_column($installed, 'type', 'name');

        foreach ($names as $name) {
            if (($types[$name] ?? null) !== self::PACKAGE_TYPE) {
                throw new RuntimeException("[{$name}] is not a node package: its composer.json must say \"type\": \"".self::PACKAGE_TYPE.'".');
            }
        }
    }

    /**
     * The name of the package a Git repository holds, which Composer needs
     * before it can install it.
     *
     * @throws RuntimeException when the repository can't be read or holds no package
     */
    protected function packageIn(string $repository, string $workingPath): string
    {
        $probe = "{$workingPath}/probe";
        $this->files->ensureDirectoryExists($probe);
        $this->files->put("{$probe}/composer.json", (string) json_encode([
            'repositories' => [...$this->repositoryEntries([$repository]), ['packagist.org' => false]],
            'config' => ['allow-plugins' => false, 'github-protocols' => ['https']],
        ]));

        $output = $this->composer($probe, ['show', '--available', '--format=json']);
        $this->files->deleteDirectory($probe);

        $names = array_values(array_unique(array_column(json_decode($output, true)['available'] ?? [], 'name')));

        if (count($names) !== 1 || ! preg_match(self::NAME_PATTERN, (string) $names[0])) {
            throw new RuntimeException("[{$repository}] is not a Git repository that holds one Composer package.");
        }

        return $names[0];
    }

    /**
     * Run Composer with plugins off and nothing asked of anyone.
     *
     * @param  list<string>  $arguments
     *
     * @throws RuntimeException with Composer's own message when it fails
     */
    protected function composer(string $workingPath, array $arguments): string
    {
        $result = Process::path($workingPath)->timeout(600)->run(['composer', ...$arguments, '--no-plugins', '--no-interaction']);

        if ($result->failed()) {
            throw new RuntimeException(trim($result->errorOutput() ?: $result->output()));
        }

        return $result->output();
    }
}
