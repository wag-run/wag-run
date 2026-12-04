<?php

namespace App\Engine;

use App\Credentials\CredentialTypeRegistry;
use App\Models\Organization;
use App\Models\Workflow;
use Composer\InstalledVersions;

/**
 * The node packages this install has, and which of them an organization
 * may use.
 *
 * An approved package is one the app itself requires in composer.json: it
 * is off until an organization admin turns it on. Any other package was
 * installed by whoever runs the install, so it is always on.
 */
class NodePackages
{
    /**
     * @var array<string, NodePackage>
     */
    protected array $packages = [];

    /**
     * @param  list<string>|null  $approved  the approved packages' names, or null to read them from composer.json
     * @param  list<string>|null  $inDevelopment  the packages installed from a local folder, or null to ask Composer
     */
    public function __construct(
        protected NodeRegistry $nodes,
        protected CredentialTypeRegistry $credentialTypes,
        protected ?array $approved = null,
        protected ?array $inDevelopment = null,
    ) {}

    public function add(NodePackage $package): void
    {
        $this->packages[$package->name()] = $package;
    }

    /**
     * @return array<string, NodePackage>
     */
    public function all(): array
    {
        return $this->packages;
    }

    /**
     * @return array<string, NodePackage>
     */
    public function approved(): array
    {
        return array_filter($this->packages, fn (NodePackage $package) => $this->isApproved($package->name()));
    }

    /**
     * @return array<string, NodePackage>
     */
    public function manuallyInstalled(): array
    {
        return array_filter($this->packages, fn (NodePackage $package) => ! $this->isApproved($package->name()));
    }

    public function isApproved(string $name): bool
    {
        $this->approved ??= array_map(strval(...), array_keys(json_decode((string) @file_get_contents(base_path('composer.json')), true)['require'] ?? []));

        return in_array($this->composerPackageOf($name), $this->approved, true);
    }

    /**
     * The Composer package a node package ships in: itself, unless it is
     * one of several groups in one Composer package.
     */
    public function composerPackageOf(string $name): string
    {
        return isset($this->packages[$name]) ? $this->packages[$name]->composerPackage() : $name;
    }

    /**
     * Whether Composer installed the package from a folder on this machine
     * (a path repository, as in "Creating nodes" in docs/), which is how a package
     * is worked on.
     */
    public function isInDevelopment(string $name): bool
    {
        if ($this->inDevelopment === null) {
            $installed = json_decode((string) @file_get_contents(base_path('vendor/composer/installed.json')), true)['packages'] ?? [];

            $this->inDevelopment = array_values(array_map(
                fn (array $package): string => (string) ($package['name'] ?? ''),
                array_filter($installed, fn (array $package): bool => ($package['dist']['type'] ?? null) === 'path'),
            ));
        }

        return in_array($this->composerPackageOf($name), $this->inDevelopment, true);
    }

    public function isEnabledFor(string $name, Organization $organization): bool
    {
        return ! $this->isApproved($name) || in_array($name, $organization->enabled_node_packages, true);
    }

    /**
     * The package that keeps a node type from this organization, because it
     * is turned off there, or null when the node may be used.
     */
    public function turnedOffFor(string $nodeType, Organization $organization): ?string
    {
        $package = $this->nodes->packageOf($nodeType);

        return $package !== null && ! $this->isEnabledFor($package, $organization) ? $package : null;
    }

    public function offersNode(string $nodeType, Organization $organization): bool
    {
        return $this->turnedOffFor($nodeType, $organization) === null;
    }

    public function offersCredentialType(string $key, Organization $organization): bool
    {
        $package = $this->credentialTypes->packageOf($key);

        return $package === null || $this->isEnabledFor($package, $organization);
    }

    /**
     * The installed version, or null for a package Composer doesn't know.
     */
    public function version(string $name): ?string
    {
        $name = $this->composerPackageOf($name);

        return InstalledVersions::isInstalled($name) ? InstalledVersions::getPrettyVersion($name) : null;
    }

    /**
     * The organization's workflows that use each package, in their draft or
     * their published version, by name.
     *
     * @return array<string, list<Workflow>>
     */
    public function workflowsUsing(Organization $organization): array
    {
        $usage = array_fill_keys(array_keys($this->packages), []);

        $workflows = Workflow::query()
            ->whereIn('workspace_id', $organization->workspaces()->select('id'))
            ->with('publishedVersion', 'workspace')
            ->orderBy('name')
            ->get();

        foreach ($workflows as $workflow) {
            $used = [];

            foreach (array_filter([$workflow->draft(), $workflow->publishedVersion?->toGraph()]) as $graph) {
                foreach ($graph->nodes as $node) {
                    $used[$this->nodes->packageOf($node->type) ?? ''] = true;
                }
            }

            foreach (array_keys($used) as $package) {
                if (isset($usage[$package])) {
                    $usage[$package][] = $workflow;
                }
            }
        }

        return $usage;
    }
}
