<?php

namespace App\Engine;

use App\Engine\Nodes\ImportedOperation;
use App\Models\ApiImport;
use App\Models\ApiOperation;
use App\Models\Organization;
use App\Support\OpenApi\OpenApiReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The APIs organizations imported from OpenAPI files, and the nodes their
 * operations become. An operation's node type is "api.<import>.<operation>",
 * and it is offered only to the organization that imported it.
 */
class ImportedApis
{
    public function __construct(protected OpenApiReader $reader) {}

    /**
     * Import an OpenAPI file for an organization, with every operation enabled.
     *
     * @return array{import: ApiImport, warnings: list<string>}
     *
     * @throws InvalidArgumentException when the file can't be imported
     */
    public function import(Organization $organization, string $document, ?string $name = null): array
    {
        $api = $this->reader->read($document);
        $name = trim((string) $name) ?: $api['name'];

        $import = DB::transaction(function () use ($organization, $api, $name) {
            $import = ApiImport::query()->create([
                'organization_id' => $organization->id,
                'name' => $name,
                'slug' => $this->freeSlug($name),
                'base_url' => $api['base_url'],
                'auth' => $api['auth'],
            ]);

            foreach ($api['operations'] as $operation) {
                $import->operations()->create($operation);
            }

            return $import;
        });

        return ['import' => $import, 'warnings' => $api['warnings']];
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
        return ! $this->isImportedType($type) || $this->operation($type)?->import->organization_id === $organization->id;
    }
}
