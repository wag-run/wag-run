<?php

namespace App\Models;

use App\Enums\NotificationKind;
use App\Enums\OrgRole;
use App\Enums\TwoFactorPolicy;
use App\Enums\WorkspacePermission;
use App\Enums\WorkspaceRole;
use App\Http\Middleware\ResolveCurrentOrganization;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\VerifyEmailNotification;
use App\Services\OidcSignIn;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Str;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * @property string $id a UUID
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string|null $pending_email the address they changed their email to, until they confirm it
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property int|null $current_workspace_id
 * @property string|null $current_organization_id
 * @property string|null $managed_by_organization_id the organization a managed account belongs to
 * @property array<string, array{database?: bool, mail?: bool}>|null $notification_preferences
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail, OAuthenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasUuids, Notifiable, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'notification_preferences' => 'array',
        ];
    }

    /**
     * Whether this person wants a kind of notification on a channel, `database`
     * (in the app) or `mail`. Both are on until they turn one off.
     */
    public function wantsNotification(NotificationKind $kind, string $channel): bool
    {
        return (bool) ($this->notification_preferences[$kind->value][$channel] ?? true);
    }

    /**
     * Send the password reset email, queued and through the organization's
     * email settings.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    /**
     * Send the email-confirmation email through the organization's email
     * settings.
     */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmailNotification);
    }

    /**
     * @return BelongsToMany<Organization, $this, OrganizationMembership, 'membership'>
     */
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class)
            ->using(OrganizationMembership::class)
            ->as('membership')
            ->withPivot(['role', 'deactivated_at', 'first_workspace_at'])
            ->withTimestamps();
    }

    /**
     * @return BelongsToMany<Workspace, $this, WorkspaceMembership, 'membership'>
     */
    public function workspaces(): BelongsToMany
    {
        return $this->belongsToMany(Workspace::class, 'workspace_user')
            ->using(WorkspaceMembership::class)
            ->as('membership')
            ->withPivot(['id', 'role'])
            ->withTimestamps();
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function currentWorkspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class, 'current_workspace_id');
    }

    /**
     * The organization the user last worked in, see {@see ResolveCurrentOrganization}.
     *
     * @return BelongsTo<Organization, $this>
     */
    public function currentOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'current_organization_id');
    }

    /**
     * The organization a managed account belongs to. On the hosted version,
     * someone signed in by an organization's provider at an email domain it
     * doesn't own gets an account of that organization's own, so the
     * organization never reaches the account they use elsewhere. A managed
     * account is in that organization only, and signs in only through its
     * providers. See {@see OidcSignIn}.
     *
     * @return BelongsTo<Organization, $this>
     */
    public function managingOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'managed_by_organization_id');
    }

    public function isManaged(): bool
    {
        return $this->managed_by_organization_id !== null;
    }

    /**
     * The organizations where the person has another account at this email:
     * their shared account's, or those whose managed accounts they hold. Each
     * is a separate sign-in, so the switcher offers to sign in there. Only
     * for a confirmed email, so an address someone merely typed in doesn't
     * show another person's organizations.
     *
     * @return SupportCollection<int, array{organization: Organization, managed: bool}>
     */
    public function otherAccountOrganizations(): SupportCollection
    {
        if (! $this->hasVerifiedEmail()) {
            return collect();
        }

        return static::query()
            ->whereKeyNot($this->id)
            ->withEmail($this->email)
            ->get()
            ->flatMap(fn (User $account) => $account->organizations()->wherePivotNull('deactivated_at')->get()
                ->map(fn (Organization $organization) => ['organization' => $organization, 'managed' => $account->isManaged()])
                ->all())
            ->sortBy(fn (array $entry) => $entry['organization']->name)
            ->values()
            ->toBase();
    }

    /**
     * Accounts that aren't managed by an organization: one per email, and
     * the only ones that sign in with a password.
     *
     * @param  Builder<User>  $query
     */
    public function scopeShared(Builder $query): void
    {
        $query->whereNull('managed_by_organization_id');
    }

    /**
     * @param  Builder<User>  $query
     */
    public function scopeManagedBy(Builder $query, Organization|string $organization): void
    {
        $query->where('managed_by_organization_id', $organization instanceof Organization ? $organization->id : $organization);
    }

    /**
     * Accounts with this email address, however it's typed. Emails are
     * stored lowercase ({@see email()}), so this compares them as stored and
     * can use the index.
     *
     * @param  Builder<User>  $query
     */
    public function scopeWithEmail(Builder $query, string $email): void
    {
        $query->where('email', static::normalizeEmail($email));
    }

    /**
     * An email address as accounts store it: trimmed and lowercase.
     */
    public static function normalizeEmail(string $email): string
    {
        return Str::lower(trim($email));
    }

    /**
     * Stores the email normalized, however it was set, so every lookup can
     * match it with {@see scopeWithEmail()}.
     *
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $value) => static::normalizeEmail($value));
    }

    /**
     * The user's membership of the current organization, see {@see Organization::current()}.
     */
    public function organizationMembership(): ?OrganizationMembership
    {
        return $this->membershipIn(Organization::current());
    }

    /**
     * The user's membership of an organization, given or by ID.
     */
    public function membershipIn(Organization|string|null $organization): ?OrganizationMembership
    {
        $organizationId = $organization instanceof Organization ? $organization->id : $organization;

        if (! $organizationId) {
            return null;
        }

        return OrganizationMembership::query()
            ->where('organization_id', $organizationId)
            ->where('user_id', $this->id)
            ->first();
    }

    /**
     * Whether the user belongs to an organization and isn't deactivated there.
     */
    public function isActiveIn(Organization|string $organization): bool
    {
        $membership = $this->membershipIn($organization);

        return $membership !== null && $membership->deactivated_at === null;
    }

    /**
     * The first word of the user's name. A name with no spaces but a dot, as a
     * provider's email-based fallback gives ("ada.lovelace"), uses the part
     * before the dot, capitalized.
     */
    public function firstName(): string
    {
        $name = trim($this->name);
        $first = Str::before($name, ' ');

        if (! str_contains($name, ' ') && str_contains($name, '.')) {
            $first = Str::ucfirst(Str::before($name, '.'));
        }

        return $first !== '' ? $first : Str::before($this->email, '@');
    }

    /**
     * Whether the user has set up and confirmed two-factor authentication.
     */
    public function hasTwoFactorSetUp(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }

    /**
     * Whether every organization the user is active in has two-factor
     * authentication disabled, so password sign-ins don't ask for a code.
     */
    public function twoFactorIsOffEverywhere(): bool
    {
        $organizations = $this->organizations()->wherePivotNull('deactivated_at')->get();

        return $organizations->isNotEmpty()
            && $organizations->every(fn (Organization $organization) => $organization->twoFactorPolicy() === TwoFactorPolicy::Disabled);
    }

    /**
     * Whether the user is active in at least one organization. Someone
     * deactivated everywhere can't sign in.
     */
    public function hasActiveMembership(): bool
    {
        return $this->organizations()->wherePivotNull('deactivated_at')->exists();
    }

    /**
     * The user's own membership of a workspace, ignoring organization-admin powers.
     */
    public function workspaceMembership(Workspace $workspace): ?WorkspaceMembership
    {
        return WorkspaceMembership::query()
            ->where('workspace_id', $workspace->id)
            ->where('user_id', $this->id)
            ->first();
    }

    public function orgRole(): ?OrgRole
    {
        return $this->organizationMembership()?->role;
    }

    public function isOrgAdmin(): bool
    {
        $membership = $this->organizationMembership();

        return $membership?->role === OrgRole::Admin && $membership->deactivated_at === null;
    }

    public function isDeactivated(): bool
    {
        return $this->organizationMembership()?->deactivated_at !== null;
    }

    /**
     * The user's effective role in a workspace. Organization admins act as Admin in
     * every workspace of their organization without being added as a member.
     */
    public function roleIn(Workspace $workspace): ?WorkspaceRole
    {
        $membership = $this->membershipIn($workspace->organization_id);

        if ($membership?->role === OrgRole::Admin && $membership->deactivated_at === null) {
            return WorkspaceRole::Admin;
        }

        return $this->workspaceMembership($workspace)?->role;
    }

    public function hasWorkspacePermission(Workspace $workspace, WorkspacePermission $permission): bool
    {
        return (bool) $this->roleIn($workspace)?->can($permission);
    }

    /**
     * Workspaces the user can move between: every workspace for organization
     * admins, else the ones they are a member of (any role, Guest included).
     *
     * @return Collection<int, Workspace>
     */
    public function accessibleWorkspaces(): Collection
    {
        return $this->accessibleWorkspacesIn(Organization::current());
    }

    /**
     * The workspaces the user can open in an organization: all of them for its
     * active admins, otherwise the ones they're a member of there.
     *
     * @return Collection<int, Workspace>
     */
    public function accessibleWorkspacesIn(?Organization $organization): Collection
    {
        if (! $organization) {
            return new Collection;
        }

        $membership = $this->membershipIn($organization);

        if ($membership?->role === OrgRole::Admin && $membership->deactivated_at === null) {
            return $organization->workspaces()->orderBy('name')->get();
        }

        return $this->workspaces()->where('organization_id', $organization->id)->orderBy('name')->get();
    }

    /**
     * IDs of workspaces where the user is a member with the Admin role.
     *
     * @return list<int>
     */
    public function administeredWorkspaceIds(): array
    {
        return array_values(WorkspaceMembership::query()
            ->where('user_id', $this->id)
            ->where('role', WorkspaceRole::Admin->value)
            ->pluck('workspace_id')
            ->map(fn (mixed $id): int => intval($id))
            ->all());
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        $initials = Str::initials($this->name, true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }
}
