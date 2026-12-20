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
 * @property string|null $addresses the only addresses a token is sent to, one URL prefix per line, so a workflow can't send a caller's token anywhere else
 * @property list<int>|null $workspace_ids the workspaces that may use it; null for all of them
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read OidcProvider $provider
 */
#[Fillable(['name', 'description', 'method', 'scopes', 'audience', 'resource', 'addresses', 'workspace_ids'])]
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

    /**
     * @return list<string>
     */
    public function addressList(): array
    {
        return preg_split('/\s+/', trim((string) $this->addresses), flags: PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Whether a token for this entry may be sent to the URL.
     */
    public function allowsUrl(string $url): bool
    {
        return self::urlMatches($this->addressList(), $url);
    }

    /**
     * Whether the URL is under one of the addresses. An address names a
     * scheme, a host, and optionally a port and a path:
     *
     * - The scheme and port must match (a missing port is the scheme's own).
     * - The host must match, or, for "*.example.com", be any subdomain of
     *   example.com (never example.com itself).
     * - The URL's path must be the address's path or below it. A path
     *   ending in "/*" means the same, so "https://example.com/*" allows
     *   the whole host, as "https://example.com" does.
     *
     * An empty list allows nothing.
     *
     * @param  list<string>  $addresses
     */
    public static function urlMatches(array $addresses, string $url): bool
    {
        $target = self::urlParts($url);

        if ($target === null) {
            return false;
        }

        foreach ($addresses as $address) {
            $allowed = self::urlParts($address);

            if ($allowed === null || $allowed['scheme'] !== $target['scheme'] || $allowed['port'] !== $target['port'] || ! self::hostMatches($allowed['host'], $target['host'])) {
                continue;
            }

            $prefix = rtrim((string) preg_replace('#/\*$#', '', $allowed['path']), '/');

            if ($prefix === '' || $target['path'] === $prefix || str_starts_with($target['path'], $prefix.'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether any of the addresses allows the host, whatever the scheme,
     * port, and path: a check on a request made only by host.
     *
     * @param  list<string>  $addresses
     */
    public static function hostAllowed(array $addresses, string $host): bool
    {
        return array_any($addresses, fn (string $address) => ($parts = self::urlParts($address)) !== null && self::hostMatches($parts['host'], strtolower($host)));
    }

    /**
     * Why an address can't be used, for the admin form, or null when it can.
     * A "*" may only stand for a subdomain ("*.example.com") or a path
     * ("https://example.com/*").
     */
    public static function addressProblem(string $address): ?string
    {
        $parts = self::urlParts($address);

        if ($parts === null) {
            return __('delegated_access.admin.address_not_a_url', ['address' => $address]);
        }

        $host = $parts['host'];
        $hostWildcard = str_starts_with($host, '*.');
        $rest = $hostWildcard ? substr($host, 2) : $host;
        $path = (string) preg_replace('#/\*$#', '', $parts['path']);

        if (str_contains($rest, '*') || str_contains($path, '*') || str_contains($address, '?') || str_contains($address, '#')) {
            return __('delegated_access.admin.address_wildcard', ['address' => $address]);
        }

        if ($hostWildcard && substr_count($rest, '.') < 1) {
            return __('delegated_access.admin.address_wildcard_too_wide', ['address' => $address]);
        }

        return null;
    }

    protected static function hostMatches(string $allowed, string $host): bool
    {
        if (str_starts_with($allowed, '*.')) {
            return str_ends_with($host, substr($allowed, 1)) && strlen($host) > strlen($allowed) - 1;
        }

        return $allowed === $host;
    }

    /**
     * @return array{scheme: string, host: string, port: int, path: string}|null
     */
    protected static function urlParts(string $url): ?array
    {
        // parse_url won't read a "*" in a host, so it stands in as a letter while parsing.
        $parts = parse_url(str_replace('://*.', '://wildcard-label.', trim($url)));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = str_replace('wildcard-label.', '*.', strtolower((string) ($parts['host'] ?? '')));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        // "/v1/../other" would pass a prefix check on "/v1" and then be sent
        // to "/other", so a path with a dot segment, even encoded, matches nothing.
        if (preg_match('#(^|/)\.{1,2}(/|$)#', rawurldecode((string) ($parts['path'] ?? ''))) === 1) {
            return null;
        }

        return [
            'scheme' => $scheme,
            'host' => $host,
            'port' => (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80)),
            'path' => (string) ($parts['path'] ?? ''),
        ];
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
