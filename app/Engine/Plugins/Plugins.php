<?php

namespace App\Engine\Plugins;

use App\Credentials\CredentialType;
use App\Engine\Graph\WorkflowGraph;
use App\Models\Execution;
use App\Models\Organization;
use App\Models\Plugin;
use App\Models\PluginVersion;
use App\Models\WorkflowVersion;

/**
 * The TypeScript plugins this install can run, and which of them each
 * organization has: the bundled ones, which every organization has and
 * which upgrade with wag, and the ones its admins installed.
 *
 * A plugin's node types are "<name>:<key>". A published workflow version
 * records the exact version of each plugin it uses
 * ({@see WorkflowVersion::$plugin_versions}) and its runs keep using that
 * version; drafts and test runs use the active one.
 */
class Plugins
{
    /**
     * @var array<string, InstalledPlugin>|null
     */
    protected ?array $bundled = null;

    public static function isPluginType(string $type): bool
    {
        return str_contains($type, ':');
    }

    /**
     * @return array{0: string, 1: string} the plugin's name and the node's key
     */
    public static function splitType(string $type): array
    {
        $at = strrpos($type, ':');

        return $at === false ? [$type, ''] : [substr($type, 0, $at), substr($type, $at + 1)];
    }

    /**
     * The plugins that ship with wag, by name.
     *
     * @return array<string, InstalledPlugin>
     */
    public function bundled(): array
    {
        if ($this->bundled !== null) {
            return $this->bundled;
        }

        $this->bundled = [];

        foreach (glob(rtrim((string) config('workflows.plugins.bundled'), '/').'/*/wag.json') ?: [] as $file) {
            try {
                $plugin = new InstalledPlugin(PluginManifest::fromFile($file), dirname($file), bundled: true);
            } catch (InvalidPlugin $e) {
                report($e);

                continue;
            }

            $this->bundled[$plugin->name()] = $plugin;
        }

        return $this->bundled;
    }

    /**
     * Every plugin an organization can use, at the version new nodes use.
     *
     * @return array<string, InstalledPlugin>
     */
    public function forOrganization(Organization $organization): array
    {
        $plugins = $this->bundled();

        $installed = Plugin::query()
            ->where('organization_id', $organization->id)
            ->whereNotNull('active_version_id')
            ->with('activeVersion')
            ->orderBy('name')
            ->get();

        foreach ($installed as $plugin) {
            if ($plugin->activeVersion !== null && ! isset($plugins[$plugin->name])) {
                $plugins[$plugin->name] = InstalledPlugin::fromVersion($plugin->activeVersion);
            }
        }

        return $plugins;
    }

    /**
     * One of the organization's plugins: the exact version given, or the
     * active one. A bundled plugin has one version, the one wag ships.
     */
    public function find(string $name, Organization $organization, ?string $version = null): ?InstalledPlugin
    {
        if (isset($this->bundled()[$name])) {
            return $this->bundled()[$name];
        }

        $plugin = Plugin::query()->where('organization_id', $organization->id)->where('name', $name)->first();

        if ($plugin === null) {
            return null;
        }

        $found = $version !== null
            ? $plugin->versions()->where('version', $version)->first()
            : $plugin->activeVersion;

        return $found ? InstalledPlugin::fromVersion($found) : null;
    }

    /**
     * The nodes and triggers an organization's plugins offer, by type.
     *
     * @return array<string, PluginNode>
     */
    public function nodesFor(Organization $organization): array
    {
        $nodes = [];

        foreach ($this->forOrganization($organization) as $plugin) {
            foreach ($this->nodesOf($plugin) as $type => $node) {
                $nodes[$type] = $node;
            }
        }

        return $nodes;
    }

    /**
     * @return array<string, PluginNode>
     */
    public function nodesOf(InstalledPlugin $plugin): array
    {
        $nodes = [];

        foreach ($plugin->manifest->triggers() as $definition) {
            $nodes[$plugin->manifest->type($definition['key'])] = new PluginTrigger($plugin, $definition);
        }

        foreach ($plugin->manifest->nodes() as $definition) {
            $nodes[$plugin->manifest->type($definition['key'])] = new PluginNode($plugin, $definition);
        }

        return $nodes;
    }

    /**
     * The node for a type in one plugin version, or null when it has none.
     */
    public function nodeIn(InstalledPlugin $plugin, string $type): ?PluginNode
    {
        return $this->nodesOf($plugin)[$type] ?? null;
    }

    /**
     * The node for a type in the organization's plugins, at the version a
     * workflow version pinned, or the active one.
     */
    public function node(string $type, Organization $organization, ?WorkflowVersion $version = null): ?PluginNode
    {
        if (! self::isPluginType($type)) {
            return null;
        }

        [$name] = self::splitType($type);
        $plugin = $this->find($name, $organization, $version?->plugin_versions[$name] ?? null);

        return $plugin ? $this->nodeIn($plugin, $type) : null;
    }

    /**
     * The node a step of this run uses: its organization's plugin, at the
     * version the run's workflow version pinned.
     */
    public function nodeForExecution(string $type, Execution $execution): ?PluginNode
    {
        return $this->node($type, $execution->workspace->organization, $execution->version);
    }

    /**
     * For the node registry, which knows no organization: the type in a
     * bundled plugin, or in any organization's active version. Whether an
     * organization may use it is {@see unavailableBecause()}.
     */
    public function anyNode(string $type): ?PluginNode
    {
        [$name] = self::splitType($type);

        if (isset($this->bundled()[$name])) {
            return $this->nodeIn($this->bundled()[$name], $type);
        }

        $version = PluginVersion::query()
            ->whereIn('id', Plugin::query()->where('name', $name)->whereNotNull('active_version_id')->select('active_version_id'))
            ->latest('id')
            ->first();

        return $version ? $this->nodeIn(InstalledPlugin::fromVersion($version), $type) : null;
    }

    /**
     * Why an organization can't use a node type: "unknown" when it has no
     * plugin with it, or null when it can (or the type isn't a plugin's).
     */
    public function unavailableBecause(string $type, Organization $organization): ?string
    {
        if (! self::isPluginType($type)) {
            return null;
        }

        return $this->node($type, $organization) === null ? 'unknown' : null;
    }

    /**
     * The exact version of each plugin a graph uses, to record on a
     * published version.
     *
     * @return array<string, string>
     */
    public function pinsFor(WorkflowGraph $graph, Organization $organization): array
    {
        $pins = [];

        foreach ($graph->nodes as $node) {
            if (! self::isPluginType($node->type)) {
                continue;
            }

            [$name] = self::splitType($node->type);
            $plugin = $pins[$name] ?? $this->find($name, $organization)?->manifest->version();

            if ($plugin !== null) {
                $pins[$name] = $plugin;
            }
        }

        ksort($pins);

        return $pins;
    }

    /**
     * The credential types an organization's plugins declare.
     *
     * @return list<CredentialType>
     */
    public function credentialTypesFor(Organization $organization): array
    {
        $types = [];

        foreach ($this->forOrganization($organization) as $plugin) {
            foreach ($plugin->manifest->credentials() as $definition) {
                $types[] = PluginCredentialType::make($plugin->manifest, $definition);
            }
        }

        return $types;
    }

    /**
     * For the credential type registry: a plugin's credential type by its
     * key, from a bundled plugin or any organization's active version.
     */
    public function anyCredentialType(string $key): ?CredentialType
    {
        if (! self::isPluginType($key)) {
            return null;
        }

        [$name, $credential] = self::splitType($key);
        $plugin = $this->bundled()[$name] ?? null;

        if ($plugin === null) {
            $version = PluginVersion::query()
                ->whereIn('id', Plugin::query()->where('name', $name)->whereNotNull('active_version_id')->select('active_version_id'))
                ->latest('id')
                ->first();
            $plugin = $version ? InstalledPlugin::fromVersion($version) : null;
        }

        $definition = $plugin ? collect($plugin->manifest->credentials())->firstWhere('key', $credential) : null;

        return $definition ? PluginCredentialType::make($plugin->manifest, $definition) : null;
    }
}
