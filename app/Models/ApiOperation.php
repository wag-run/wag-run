<?php

namespace App\Models;

use Database\Factories\ApiOperationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One operation of an imported API, such as "GET /tickets/{id}". Workflows
 * save its node type, so its key never changes.
 *
 * @property int $id
 * @property int $api_import_id
 * @property string $key
 * @property string $method
 * @property string $path
 * @property string $label
 * @property string|null $description
 * @property bool $enabled
 * @property bool $removed_upstream whether a newer file of the API no longer has it; it is kept so workflows that use it keep their settings
 * @property list<array{name: string, label: string, in: string, param: string, type: string, required: bool, options?: array<string, string>, description?: string}> $inputs
 * @property list<array<string, mixed>> $outputs as Output::toArray() writes them
 * @property array{content_type: string, mode: string}|null $body how the request body is sent: "fields" (one input per property) or "raw"
 * @property-read ApiImport $import
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['api_import_id', 'key', 'method', 'path', 'label', 'description', 'enabled', 'removed_upstream', 'inputs', 'outputs', 'body'])]
class ApiOperation extends Model
{
    /** @use HasFactory<ApiOperationFactory> */
    use HasFactory;

    /**
     * The start of every imported operation's node type.
     */
    public const TYPE_PREFIX = 'api.';

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'removed_upstream' => 'boolean',
            'inputs' => 'array',
            'outputs' => 'array',
            'body' => 'array',
        ];
    }

    /**
     * @return BelongsTo<ApiImport, $this>
     */
    public function import(): BelongsTo
    {
        return $this->belongsTo(ApiImport::class, 'api_import_id');
    }

    /**
     * The node type workflows save, such as "api.acme-helpdesk-x7k2.create_ticket".
     */
    public function nodeType(): string
    {
        return self::TYPE_PREFIX.$this->import->slug.'.'.$this->key;
    }
}
