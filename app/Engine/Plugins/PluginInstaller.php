<?php

namespace App\Engine\Plugins;

use App\Models\Organization;
use App\Models\Plugin;
use App\Models\PluginVersion;
use App\Models\User;
use FilesystemIterator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PharData;
use RecursiveIteratorIterator;
use Throwable;
use ZipArchive;

/**
 * Installs TypeScript plugins for an organization, in two steps: stage()
 * fetches a plugin and checks it, so an admin can see the permissions it
 * asks for, and install() keeps it once they approve.
 *
 * Sources: an npm package by name and range ("@acme/wag-nodes@^1.0"),
 * resolved from the registry's metadata and checked against its integrity
 * hash, with no npm on the server; an https address of a release archive;
 * or an archive or folder on this machine (an upload, or a path given on
 * the command line). Only wag.json and the bundle it names are kept.
 */
class PluginInstaller
{
    /**
     * Fetch a plugin and check its manifest and bundle.
     *
     * @throws InvalidPlugin
     */
    public function stage(string $source, ?string $uploadName = null): StagedPlugin
    {
        $source = trim($source);

        return match (true) {
            $uploadName !== null => $this->fromArchive($source, 'upload', $uploadName),
            str_starts_with($source, 'https://') => $this->fromUrl($source),
            str_starts_with($source, 'http://') => throw new InvalidPlugin([__('plugins.errors.https_only')]),
            is_dir($source) => $this->fromFolder($source, 'path', $source),
            is_file($source) => $this->fromArchive($source, 'path', $source),
            default => $this->fromNpm($source),
        };
    }

    /**
     * Keep a staged plugin for the organization and make it the active
     * version, with its permissions as approved. Earlier versions are kept
     * for the published workflows that use them.
     *
     * @throws InvalidPlugin
     */
    public function install(Organization $organization, StagedPlugin $staged, ?User $approver = null): PluginVersion
    {
        $manifest = $staged->manifest;

        if (isset(app(Plugins::class)->bundled()[$manifest->name()])) {
            throw new InvalidPlugin([__('plugins.errors.bundled_name', ['name' => $manifest->name()])]);
        }

        return DB::transaction(function () use ($organization, $staged, $manifest, $approver) {
            $plugin = Plugin::query()->firstOrNew(['organization_id' => $organization->id, 'name' => $manifest->name()]);
            $plugin->fill(['label' => $manifest->label(), 'source' => $staged->source, 'source_ref' => $staged->sourceRef]);
            $plugin->installed_by ??= $approver?->id;
            $plugin->save();

            $version = $plugin->versions()->where('version', $manifest->version())->first();

            if ($version !== null && $version->sha256 !== $staged->sha256) {
                throw new InvalidPlugin([__('plugins.errors.version_changed', ['version' => $manifest->version()])]);
            }

            if ($version === null) {
                $path = $organization->id.'/'.Str::slug(str_replace(['@', '/'], ['', '-'], $manifest->name())).'/'.$manifest->version().'-'.substr($staged->sha256, 0, 12);
                $target = rtrim((string) config('workflows.plugins.storage'), '/').'/'.$path;

                File::ensureDirectoryExists(dirname($target.'/'.$manifest->main()));
                File::copy($staged->directory.'/wag.json', $target.'/wag.json');
                File::copy($staged->directory.'/'.$manifest->main(), $target.'/'.$manifest->main());

                $version = $plugin->versions()->create([
                    'version' => $manifest->version(),
                    'manifest' => $manifest->data,
                    'path' => $path,
                    'sha256' => $staged->sha256,
                    'integrity' => $staged->integrity,
                    'approved_permissions' => $manifest->permissions(),
                    'approved_by' => $approver?->id,
                ]);
            } else {
                $version->forceFill(['approved_permissions' => $manifest->permissions(), 'approved_by' => $approver?->id])->save();
            }

            $plugin->forceFill(['active_version_id' => $version->id])->save();
            File::deleteDirectory($staged->directory);

            return $version;
        });
    }

    /**
     * What a staged plugin asks for beyond what the organization approved
     * for its active version: everything, for a plugin it doesn't have yet.
     *
     * @return array{hosts: list<string>, credential_types: list<string>}
     */
    public function newPermissions(Organization $organization, StagedPlugin $staged): array
    {
        $active = Plugin::query()
            ->where('organization_id', $organization->id)
            ->where('name', $staged->manifest->name())
            ->first()?->activeVersion;

        return $staged->permissionsBeyond($active?->approved_permissions);
    }

    /**
     * @throws InvalidPlugin
     */
    protected function fromNpm(string $spec): StagedPlugin
    {
        if (! preg_match('/^(@[a-z0-9-~][a-z0-9-._~]*\/[a-z0-9-~][a-z0-9-._~]*|[a-z0-9-~][a-z0-9-._~]*)(?:@(.+))?$/', $spec, $parts)) {
            throw new InvalidPlugin([__('plugins.errors.unknown_source', ['source' => $spec])]);
        }

        $name = $parts[1];
        $range = trim($parts[2] ?? '');
        $registry = (string) config('workflows.plugins.npm_registry');
        $response = Http::timeout(30)->acceptJson()->get($registry.'/'.str_replace('/', '%2F', $name));

        if (! $response->successful()) {
            throw new InvalidPlugin([__('plugins.errors.npm_not_found', ['name' => $name])]);
        }

        $versions = array_map(strval(...), array_keys((array) $response->json('versions', [])));
        $version = $range === '' || $range === 'latest'
            ? $response->json('dist-tags.latest')
            : NpmRange::best($range, $versions);

        $dist = is_string($version) ? ($response->json('versions')[$version]['dist'] ?? null) : null;

        if (! is_array($dist) || ! is_string($dist['tarball'] ?? null)) {
            throw new InvalidPlugin([__('plugins.errors.npm_no_version', ['name' => $name, 'range' => $range ?: 'latest'])]);
        }

        $integrity = (string) ($dist['integrity'] ?? '');
        $archive = $this->download($dist['tarball']);

        if (! str_starts_with($integrity, 'sha512-') || ! hash_equals(substr($integrity, 7), base64_encode((string) hash_file('sha512', $archive, true)))) {
            @unlink($archive);

            throw new InvalidPlugin([__('plugins.errors.integrity')]);
        }

        $staged = $this->fromArchive($archive, 'npm', $range === '' ? $name : "{$name}@{$range}", $integrity, 'archive.tgz');
        @unlink($archive);

        if ($staged->manifest->name() !== $name || $staged->manifest->version() !== $version) {
            throw new InvalidPlugin([__('plugins.errors.npm_mismatch', ['name' => $name, 'version' => (string) $version])]);
        }

        return $staged;
    }

    /**
     * An https archive. An address ending in "#sha256=<hash>" is checked
     * against that hash.
     *
     * @throws InvalidPlugin
     */
    protected function fromUrl(string $url): StagedPlugin
    {
        [$address, $fragment] = array_pad(explode('#', $url, 2), 2, '');
        $archive = $this->download($address);

        if (str_starts_with($fragment, 'sha256=') && ! hash_equals(strtolower(substr($fragment, 7)), (string) hash_file('sha256', $archive))) {
            @unlink($archive);

            throw new InvalidPlugin([__('plugins.errors.integrity')]);
        }

        try {
            return $this->fromArchive($archive, 'url', $url, null, basename((string) parse_url($address, PHP_URL_PATH)));
        } finally {
            @unlink($archive);
        }
    }

    /**
     * @throws InvalidPlugin
     */
    protected function download(string $url): string
    {
        if (! str_starts_with($url, 'https://')) {
            throw new InvalidPlugin([__('plugins.errors.https_only')]);
        }

        $file = tempnam(sys_get_temp_dir(), 'wag-plugin-');
        $limit = (int) config('workflows.plugins.max_archive_bytes');

        try {
            $response = Http::guarded()->timeout(60)->withOptions([
                'sink' => $file,
                'progress' => function (int $expected, int $received) use ($limit) {
                    if ($expected > $limit || $received > $limit) {
                        throw new InvalidPlugin([__('plugins.errors.too_large')]);
                    }
                },
            ])->get($url);
        } catch (InvalidPlugin $e) {
            @unlink($file);

            throw $e;
        } catch (Throwable $e) {
            @unlink($file);

            throw new InvalidPlugin([__('plugins.errors.download_failed', ['message' => $e->getMessage()])]);
        }

        if (! $response->successful()) {
            @unlink($file);

            throw new InvalidPlugin([__('plugins.errors.download_failed', ['message' => $response->status()])]);
        }

        if ($response->body() !== '' && filesize($file) === 0) {
            file_put_contents($file, $response->body());
        }

        return $file;
    }

    /**
     * Read wag.json and its bundle out of a .tgz, .tar.gz, or .zip archive,
     * without extracting anything else.
     *
     * @param  'npm'|'url'|'upload'|'path'  $source
     *
     * @throws InvalidPlugin
     */
    protected function fromArchive(string $file, string $source, string $sourceRef, ?string $integrity = null, ?string $name = null): StagedPlugin
    {
        $name = strtolower($name ?? basename($file));
        $entries = [];

        if (filesize($file) > (int) config('workflows.plugins.max_archive_bytes')) {
            throw new InvalidPlugin([__('plugins.errors.too_large')]);
        }

        try {
            if (str_ends_with($name, '.zip')) {
                $zip = new ZipArchive;

                if ($zip->open($file) !== true) {
                    throw new InvalidPlugin([__('plugins.errors.bad_archive')]);
                }

                for ($index = 0; $index < $zip->numFiles; $index++) {
                    $entry = (string) $zip->getNameIndex($index);

                    if (! str_ends_with($entry, '/')) {
                        $entries[$entry] = fn () => (string) $zip->getFromIndex($index);
                    }
                }
            } else {
                $copy = tempnam(sys_get_temp_dir(), 'wag-plugin-').'.tar.gz';
                copy($file, $copy);
                $phar = new PharData($copy);

                foreach (new RecursiveIteratorIterator($phar, RecursiveIteratorIterator::LEAVES_ONLY) as $entry) {
                    $path = substr($entry->getPathname(), strlen('phar://'.$copy.'/'));
                    $entries[$path] = fn () => (string) file_get_contents($entry->getPathname());
                }
            }

            return $this->stageFrom($entries, $source, $sourceRef, $integrity);
        } catch (InvalidPlugin $e) {
            throw $e;
        } catch (Throwable) {
            throw new InvalidPlugin([__('plugins.errors.bad_archive')]);
        } finally {
            if (isset($copy)) {
                @unlink($copy);
            }
        }
    }

    /**
     * @param  'path'  $source
     *
     * @throws InvalidPlugin
     */
    protected function fromFolder(string $folder, string $source, string $sourceRef): StagedPlugin
    {
        $folder = rtrim((string) realpath($folder), '/');
        $entries = [];

        foreach (new RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && ! str_contains($file->getPathname(), '/node_modules/')) {
                $path = $file->getPathname();
                $entries[substr($path, strlen($folder) + 1)] = fn () => (string) file_get_contents($path);
            }
        }

        return $this->stageFrom($entries, $source, $sourceRef);
    }

    /**
     * Find the shallowest wag.json, read the manifest, and copy it and its
     * bundle into a temporary folder.
     *
     * @param  array<string, callable(): string>  $entries  file contents by path in the archive
     * @param  'npm'|'url'|'upload'|'path'  $source
     *
     * @throws InvalidPlugin
     */
    protected function stageFrom(array $entries, string $source, string $sourceRef, ?string $integrity = null): StagedPlugin
    {
        $manifests = array_filter(array_keys($entries), fn (string $path) => basename($path) === 'wag.json' && ! str_contains($path, '..'));
        usort($manifests, fn (string $a, string $b) => substr_count($a, '/') <=> substr_count($b, '/'));

        if ($manifests === []) {
            throw new InvalidPlugin([__('plugins.errors.no_manifest')]);
        }

        $root = dirname($manifests[0]);
        $prefix = $root === '.' ? '' : $root.'/';
        $data = json_decode($entries[$manifests[0]](), true);

        if (! is_array($data)) {
            throw new InvalidPlugin([__('plugins.errors.no_manifest')]);
        }

        $manifest = PluginManifest::fromArray($data);
        $bundle = $entries[$prefix.$manifest->main()] ?? null;

        if ($bundle === null) {
            throw new InvalidPlugin([__('plugins.errors.bundle_missing', ['plugin' => $manifest->name()])]);
        }

        $contents = $bundle();
        $directory = sys_get_temp_dir().'/wag-plugin-'.Str::random(16);

        File::ensureDirectoryExists(dirname($directory.'/'.$manifest->main()));
        File::put($directory.'/wag.json', json_encode($manifest->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        File::put($directory.'/'.$manifest->main(), $contents);

        return new StagedPlugin($manifest, $directory, $source, $sourceRef, hash('sha256', $contents), $integrity);
    }
}
