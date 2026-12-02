<?php

namespace App\Engine;

use App\Engine\Nodes\ImportedOperation;
use App\Models\ApiImport;
use App\Models\ApiOperation;
use App\Models\Organization;
use App\Models\Workflow;
use App\Support\OpenApi\OpenApiReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * The APIs organizations imported from OpenAPI files, and the nodes their
 * operations become. An operation's node type is "api.<import>.<operation>",
 * and it is offered only to the organization that imported it.
 */
class ImportedApis
{
    public function __construct(protected OpenApiReader $reader) {}

    /**
     * Import an OpenAPI file for an organization.
     *
     * @param  list<string>|null  $enabled  the keys of the operations to offer as nodes, or null for all of them
     * @return array{import: ApiImport, warnings: list<string>}
     *
     * @throws InvalidArgumentException when the file can't be imported
     */
    public function import(Organization $organization, string $document, ?string $name = null, ?string $baseUrl = null, ?array $enabled = null): array
    {
        $api = $this->reader->read($document);
        $name = trim((string) $name) ?: $api['name'];

        $import = DB::transaction(function () use ($organization, $api, $name, $baseUrl, $enabled) {
            $import = ApiImport::query()->create([
                'organization_id' => $organization->id,
                'name' => $name,
                'slug' => $this->freeSlug($name),
                'base_url' => rtrim(trim((string) $baseUrl), '/') ?: $api['base_url'],
                'auth' => $api['auth'],
            ]);

            foreach ($api['operations'] as $operation) {
                $import->operations()->create([...$operation, 'enabled' => $enabled === null || in_array($operation['key'], $enabled, true)]);
            }

            return $import;
        });

        return ['import' => $import, 'warnings' => $api['warnings']];
    }

    /**
     * Update an imported API from a newer version of its file. Operations are
     * matched by key, so workflows keep working: one still in the file takes
     * its new definition and keeps whether it is offered, a new one is added
     * without being offered, and one the file no longer has is kept and
     * marked as removed upstream. The API's name and base URL stay as they
     * are, unless it has no base URL yet.
     *
     * @return array{added: list<string>, updated: list<string>, removed: list<string>, warnings: list<string>}
     *
     * @throws InvalidArgumentException when the file can't be imported
     */
    public function reimport(ApiImport $import, string $document): array
    {
        $api = $this->reader->read($document);

        return DB::transaction(function () use ($import, $api) {
            $existing = $import->operations()->get()->keyBy('key');
            $result = ['added' => [], 'updated' => [], 'removed' => [], 'warnings' => $api['warnings']];

            $import->update([
                'auth' => $api['auth'],
                'base_url' => trim($import->base_url) === '' ? $api['base_url'] : $import->base_url,
            ]);

            foreach ($api['operations'] as $operation) {
                $current = $existing->pull($operation['key']);

                if ($current) {
                    $current->update([...$operation, 'removed_upstream' => false]);
                    $result['updated'][] = $operation['key'];
                } else {
                    $import->operations()->create([...$operation, 'enabled' => false]);
                    $result['added'][] = $operation['key'];
                }
            }

            foreach ($existing as $gone) {
                $gone->update(['removed_upstream' => true]);
                $result['removed'][] = $gone->key;
            }

            return $result;
        });
    }

    /**
     * An OpenAPI file from an address, fetched as any workflow request is,
     * so it can't reach the install's own network.
     *
     * @throws InvalidArgumentException when it can't be fetched
     */
    public function fetch(string $url): string
    {
        if (! preg_match('#^https?://#i', $url)) {
            throw new InvalidArgumentException(__('imports.url_invalid'));
        }

        try {
            $response = Http::guarded()->timeout(15)->withOptions(['stream' => false])->get($url);
        } catch (Throwable $e) {
            throw new InvalidArgumentException(__('imports.url_unreachable', ['message' => $e->getPrevious()?->getMessage() ?? $e->getMessage()]), previous: $e);
        }

        if (! $response->successful()) {
            throw new InvalidArgumentException(__('imports.url_answered', ['status' => $response->status()]));
        }

        return $response->body();
    }

    /**
     * The organization's workflows that use each import's operations, in
     * their draft or their published version, by import ID.
     *
     * @return array<int, list<Workflow>>
     */
    public function workflowsUsing(Organization $organization): array
    {
        $slugs = $organization->apiImports()->pluck('id', 'slug')->all();
        $usage = array_fill_keys(array_values($slugs), []);

        if ($slugs === []) {
            return $usage;
        }

        $workflows = Workflow::query()
            ->whereIn('workspace_id', $organization->workspaces()->select('id'))
            ->with('publishedVersion', 'workspace')
            ->orderBy('name')
            ->get();

        foreach ($workflows as $workflow) {
            $used = [];

            foreach (array_filter([$workflow->draft(), $workflow->publishedVersion?->toGraph()]) as $graph) {
                foreach ($graph->nodes as $node) {
                    if ($this->isImportedType($node->type)) {
                        $slug = explode('.', substr($node->type, strlen(ApiOperation::TYPE_PREFIX)), 2)[0];

                        if (isset($slugs[$slug])) {
                            $used[$slugs[$slug]] = true;
                        }
                    }
                }
            }

            foreach (array_keys($used) as $id) {
                $usage[$id][] = $workflow;
            }
        }

        return $usage;
    }

    /**
     * The nodes an organization's imported operations offer, by type.
     *
     * @return array<string, ImportedOperation>
     */
    public function nodesFor(Organization $organization): array
    {
        $nodes = [];

        $operations = ApiOperation::query()
            ->with('import')
            ->where('enabled', true)
            ->whereHas('import', fn ($query) => $query->where('organization_id', $organization->id))
            ->orderBy('id')
            ->get();

        foreach ($operations as $operation) {
            $nodes[$operation->nodeType()] = new ImportedOperation($operation);
        }

        return $nodes;
    }

    /**
     * The import's name with a random suffix, so two imports never share a
     * node type.
     */
    protected function freeSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name) ?: 'api', 60, '');

        do {
            $slug = $base.'-'.Str::lower(Str::random(4));
        } while (ApiImport::query()->where('slug', $slug)->exists());

        return $slug;
    }

    public function isImportedType(string $type): bool
    {
        return str_starts_with($type, ApiOperation::TYPE_PREFIX);
    }

    /**
     * The operation behind a node type, or null when there is none.
     */
    public function operation(string $type): ?ApiOperation
    {
        if (! $this->isImportedType($type)) {
            return null;
        }

        $parts = explode('.', substr($type, strlen(ApiOperation::TYPE_PREFIX)), 2);

        if (count($parts) !== 2) {
            return null;
        }

        return ApiOperation::query()
            ->with('import')
            ->where('key', $parts[1])
            ->whereHas('import', fn ($query) => $query->where('slug', $parts[0]))
            ->first();
    }

    /**
     * The node for an imported operation's type, for the node registry.
     */
    public function node(string $type): ?ImportedOperation
    {
        $operation = $this->operation($type);

        return $operation ? new ImportedOperation($operation) : null;
    }

    /**
     * Whether an organization may use a node type. Every type but an
     * imported operation's is decided elsewhere.
     */
    public function availableTo(string $type, Organization $organization): bool
    {
        return $this->unavailableBecause($type, $organization) === null;
    }

    /**
     * Why an organization may not use a node type: "unknown" when it isn't
     * one of its imported operations, "disabled" when it is but isn't
     * offered, or null when it may.
     */
    public function unavailableBecause(string $type, Organization $organization): ?string
    {
        if (! $this->isImportedType($type)) {
            return null;
        }

        $operation = $this->operation($type);

        return match (true) {
            $operation === null || $operation->import->organization_id !== $organization->id => 'unknown',
            ! $operation->enabled => 'disabled',
            default => null,
        };
    }
}
