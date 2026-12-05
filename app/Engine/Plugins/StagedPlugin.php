<?php

namespace App\Engine\Plugins;

/**
 * A plugin fetched and checked, waiting for an admin to approve its
 * permissions: its manifest and its two files in a temporary folder.
 */
final readonly class StagedPlugin
{
    /**
     * @param  'npm'|'directory'|'url'|'upload'|'path'  $source
     */
    public function __construct(
        public PluginManifest $manifest,
        public string $directory,
        public string $source,
        public string $sourceRef,
        public string $sha256,
        public ?string $integrity = null,
    ) {}

    /**
     * What this version asks for beyond what an approved set allows.
     *
     * @param  array{hosts: list<string>, credential_types: list<string>}|null  $approved
     * @return array{hosts: list<string>, credential_types: list<string>}
     */
    public function permissionsBeyond(?array $approved): array
    {
        $asked = $this->manifest->permissions();

        return [
            'hosts' => array_values(array_diff($asked['hosts'], $approved['hosts'] ?? [])),
            'credential_types' => array_values(array_diff($asked['credential_types'], $approved['credential_types'] ?? [])),
        ];
    }
}
