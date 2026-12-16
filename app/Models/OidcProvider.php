<?php

namespace App\Models;

use Database\Factories\OidcProviderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An OpenID Connect provider people can sign in with, configured by organization
 * admins in the UI. The client secret is encrypted at rest.
 *
 * @property string $id a UUID
 * @property string $organization_id
 * @property string $name
 * @property string $issuer
 * @property string $client_id
 * @property string $client_secret
 * @property string $scopes
 * @property bool $enabled
 * @property bool $allow_registration
 * @property bool $trust_email
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Organization $organization
 * @property-read Collection<int, OidcDomain> $domains
 * @property-read Collection<int, DelegatedAccess> $delegatedAccesses
 * @property-read int $ready_count linked identities with a refresh token, when counted with withCount('identities as ready_count')
 */
#[Fillable(['name', 'issuer', 'client_id', 'client_secret', 'scopes', 'enabled', 'allow_registration', 'trust_email'])]
#[Hidden(['client_secret'])]
class OidcProvider extends Model
{
    /** @use HasFactory<OidcProviderFactory> */
    use HasFactory, HasUuids;

    protected function casts(): array
    {
        return [
            'client_secret' => 'encrypted',
            'enabled' => 'boolean',
            'allow_registration' => 'boolean',
            'trust_email' => 'boolean',
        ];
    }

    /**
     * The issuer without a trailing slash, as discovery documents give it.
     */
    public function normalizedIssuer(): string
    {
        return rtrim($this->issuer, '/');
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return HasMany<OidcIdentity, $this>
     */
    public function identities(): HasMany
    {
        return $this->hasMany(OidcIdentity::class);
    }

    /**
     * @return HasMany<OidcDomain, $this>
     */
    public function domains(): HasMany
    {
        return $this->hasMany(OidcDomain::class);
    }

    /**
     * The services runs may call as the members who sign in with this
     * provider ({@see DelegatedAccess}).
     *
     * @return HasMany<DelegatedAccess, $this>
     */
    public function delegatedAccesses(): HasMany
    {
        return $this->hasMany(DelegatedAccess::class);
    }

    /**
     * Whether runs may act as members who sign in with this provider, so
     * their sign-ins are kept.
     */
    public function delegatesAccess(): bool
    {
        return $this->delegatedAccesses()->exists();
    }

    /**
     * Whether the provider is Google, which asks for offline access its own
     * way and rejects the offline_access scope.
     */
    public function isGoogle(): bool
    {
        return $this->normalizedIssuer() === 'https://accounts.google.com';
    }

    /**
     * The provider's domain that the email is on, verified or not, or null
     * when it has none. Each check below reads the provider's loaded domains,
     * so working through several costs one query.
     */
    public function domainFor(?string $email): ?OidcDomain
    {
        $domain = OidcDomain::ofEmail($email);

        return $domain === null ? null : $this->domains->firstWhere('domain', $domain);
    }

    /**
     * Whether the provider gives new people an account. It needs verified
     * email domains as well as the switch, because only people on its domains
     * can reach it from the sign-in page, and its sign-in URL is public.
     */
    public function createsAccounts(): bool
    {
        return $this->allow_registration && $this->domains->contains(fn (OidcDomain $domain) => $domain->isVerified());
    }

    /**
     * Whether the email is on one of the provider's verified domains, so the
     * provider may speak for it: create its account, or link to an existing
     * one by email. On a self-hosted install every domain counts as verified.
     */
    public function ownsEmail(?string $email): bool
    {
        return $this->domainFor($email)?->isVerified() ?? false;
    }

    /**
     * Whether one of the provider's domains, verified or not, includes the
     * email. The sign-in page lists such a provider first.
     */
    public function claimsEmail(?string $email): bool
    {
        return $this->domainFor($email) !== null;
    }

    /**
     * Whether someone with this email address may sign in with the provider:
     * any address when it has no domains, otherwise only those on one of them.
     */
    public function acceptsEmail(?string $email): bool
    {
        return $this->domains->isEmpty() || $this->claimsEmail($email);
    }
}
