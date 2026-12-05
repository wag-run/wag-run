<?php

namespace App\Models;

use App\Enums\DelegatedAccessMethod;
use App\Services\DelegatedTokens;
use Database\Factories\DelegatedAccessFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A service that runs may call as the person who started them, with a token
 * the organization's sign-in provider issues for that person
 * ({@see DelegatedTokens}). Organization admins keep this list;
 * workflow editors can only choose from it, in a node's authentication
 * setting, as "<name> (as the caller)".
 *
 * A node refers to an entry as "delegated:<id>" ({@see self::reference()}),
 * so it never collides with a workspace credential's id.
 *
 * @property string $id a UUID
 * @property string $oidc_provider_id
 * @property string $name
 * @property string|null $description
 * @property DelegatedAccessMethod $method
 * @property string|null $scopes separated by spaces
 * @property string|null $audience for a token exchange
 * @property string|null $resource for a token exchange (RFC 8707)
 * @property list<int>|null $workspace_ids the workspaces that may use it; null for all of them
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read OidcProvider $provider
 */
#[Fillable(['name', 'description', 'method', 'scopes', 'audience', 'resource', 'workspace_ids'])]
class DelegatedAccess extends Model
{
    /** @use HasFactory<DelegatedAccessFactory> */
    use HasFactory, HasUuids;

    /**
     * What a node's authentication setting holds for an entry, before its id.
     */
    public const PREFIX = 'delegated:';

    /**
     * The credential type key such a setting reads as, so a node lists
     * entries by naming it among the types it accepts.
     */
    public const CREDENTIAL_TYPE = 'delegated_access';

    protected function casts(): array
    {
        return [
            'method' => DelegatedAccessMethod::class,
            'workspace_ids' => 'array',
        ];
    }

    /**
     * What a node's authentication setting holds to use this entry.
     */
    public function reference(): string
    {
        return self::PREFIX.$this->id;
    }

    /**
     * The entry's id in a node's authentication setting, or null when the
     * setting names a workspace credential instead.
     */
    public static function idFromReference(mixed $value): ?string
    {
        return is_string($value) && str_starts_with($value, self::PREFIX) ? substr($value, strlen(self::PREFIX)) : null;
    }

    /**
     * How editors see the entry in a node's authentication setting.
     */
    public function label(): string
    {
        return __('delegated_access.name_as_the_caller', ['name' => $this->name]);
    }

    /**
     * @return list<string>
     */
    public function scopeList(): array
    {
        return preg_split('/\s+/', trim((string) $this->scopes), flags: PREG_SPLIT_NO_EMPTY) ?: [];
    }

    public function availableIn(Workspace $workspace): bool
    {
        return $this->workspace_ids === null || in_array($workspace->id, array_map('intval', $this->workspace_ids), true);
    }

    /**
     * The entries runs in this workspace may use: those of the workspace's
     * organization's turned-on providers that are offered to it.
     *
     * @return Collection<int, self>
     */
    public static function availableTo(Workspace $workspace): Collection
    {
        return self::query()
            ->with('provider')
            ->whereHas('provider', fn ($query) => $query->where('organization_id', $workspace->organization_id)->where('enabled', true))
            ->orderBy('name')
            ->get()
            ->filter(fn (self $entry) => $entry->availableIn($workspace))
            ->values();
    }

    /**
     * @return BelongsTo<OidcProvider, $this>
     */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(OidcProvider::class, 'oidc_provider_id');
    }

    /**
     * @return HasMany<DelegatedAccessToken, $this>
     */
    public function tokens(): HasMany
    {
        return $this->hasMany(DelegatedAccessToken::class);
    }
}
