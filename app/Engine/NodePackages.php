<?php

namespace App\Engine;

use App\Credentials\CredentialTypeRegistry;
use App\Models\Organization;
use App\Models\Workflow;
use Composer\InstalledVersions;
use Illuminate\Database\Eloquent\Collection;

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
     */
    public function __construct(
        protected NodeRegistry $nodes,
        protected CredentialTypeRegistry $credentialTypes,
        protected ?array $approved = null,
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

        return in_array($name, $this->approved, true);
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
        return InstalledVersions::isInstalled($name) ? InstalledVersions::getPrettyVersion($name) : null;
    }

    /**
     * The organization's workflows whose draft or published version uses
     * one of the package's nodes.
     *
     * @return Collection<int, Workflow>
     */
    public function workflowsUsing(string $name, Organization $organization): Collection
    {
        return Workflow::query()
            ->whereIn('workspace_id', $organization->workspaces()->select('id'))
            ->with('publishedVersion')
            ->get()
            ->filter(function (Workflow $workflow) use ($name) {
                foreach (array_filter([$workflow->draft(), $workflow->publishedVersion?->toGraph()]) as $graph) {
                    foreach ($graph->nodes as $node) {
                        if ($this->nodes->packageOf($node->type) === $name) {
                            return true;
                        }
                    }
                }

                return false;
            })
            ->values();
    }
}
