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
 * actions can be a node. Its slug is part of those nodes' types, so it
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
     * The credential types its actions can sign in with: the one its file
     * names, and delegated access when that sends a bearer token, so a step
     * can call the API as the person who started the run.
     *
     * @return list<string>
     */
    public function credentialTypes(): array
    {
        if ($this->auth === null) {
            return [];
        }

        return $this->takesBearerToken()
            ? [$this->auth['credential_type'], DelegatedAccess::CREDENTIAL_TYPE]
            : [$this->auth['credential_type']];
    }

    /**
     * Whether the file signs in with a bearer token in the Authorization
     * header: HTTP bearer or OAuth 2. An API key in a header of its own, or
     * HTTP Basic, takes something else.
     */
    public function takesBearerToken(): bool
    {
        $auth = $this->auth;

        return match ($auth['credential_type'] ?? null) {
            'oauth2' => true,
            'api_token' => strcasecmp($auth['header'] ?? '', 'Authorization') === 0 && strcasecmp($auth['prefix'] ?? '', 'Bearer') === 0,
            default => false,
        };
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return HasMany<ApiAction, $this>
     */
    public function actions(): HasMany
    {
        return $this->hasMany(ApiAction::class);
    }
}
