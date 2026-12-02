<?php

namespace App\Models;

use Database\Factories\ApiImportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An API an organization imported from an OpenAPI file. Each of its
 * operations can be a node. Its slug is part of those nodes' types, so it
 * never changes.
 *
 * @property int $id
 * @property string $organization_id
 * @property string $name
 * @property string $slug
 * @property string $base_url
 * @property array{credential_type: string, header?: string, prefix?: string, authorize_url?: string, token_url?: string, scopes?: list<string>}|null $auth how the file says to authenticate, as the credential type that does it
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['organization_id', 'name', 'slug', 'base_url', 'auth'])]
class ApiImport extends Model
{
    /** @use HasFactory<ApiImportFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'auth' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return HasMany<ApiOperation, $this>
     */
    public function operations(): HasMany
    {
        return $this->hasMany(ApiOperation::class);
    }
}
