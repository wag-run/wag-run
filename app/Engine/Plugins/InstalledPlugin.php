<?php

namespace App\Engine\Plugins;

use App\Models\PluginVersion;

/**
 * One version of a plugin this install can run: a bundled plugin that ships
 * with wag, or a version an organization installed.
 */
final readonly class InstalledPlugin
{
    public function __construct(
        public PluginManifest $manifest,
        public string $directory,
        public bool $bundled = false,
        public ?PluginVersion $version = null,
    ) {}

    public static function fromVersion(PluginVersion $version): self
    {
        return new self(
            PluginManifest::fromArray($version->manifest),
            rtrim((string) config('workflows.plugins.storage'), '/').'/'.$version->path,
            version: $version,
        );
    }

    public function name(): string
    {
        return $this->manifest->name();
    }

    public function bundlePath(): string
    {
        return $this->directory.'/'.$this->manifest->main();
    }

    /**
     * The permissions this version may use: what an admin approved for an
     * installed version, what the manifest asks for in a bundled one.
     *
     * @return array{hosts: list<string>, credential_types: list<string>}
     */
    public function permissions(): array
    {
        return $this->version !== null ? $this->version->approved_permissions : $this->manifest->permissions();
    }
}
