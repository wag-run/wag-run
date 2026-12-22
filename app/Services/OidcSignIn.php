<?php

namespace App\Services;

use App\Enums\OrgRole;
use App\Models\OidcIdentity;
use App\Models\OidcProvider;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Finds or creates the user an OIDC sign-in belongs to. A provider with email
 * domains turns away any other address first, on every sign-in, including
 * people linked before the domains were set.
 *
 * The account, first match wins:
 *
 * 1. The user already linked to the provider's subject. A provider that has
 *    stopped owning a linked shared account's domain no longer reaches it:
 *    the link ends, and the person's membership moves onto a managed account.
 * 2. The organization's managed account for the email.
 * 3. On the hosted version, when the provider doesn't own the email's domain,
 *    an account managed by the provider's organization ({@see ManagedAccounts}),
 *    never the person's shared one, so one organization's provider can't reach
 *    the account they use elsewhere: a member has their membership moved onto
 *    it, and someone with a pending invitation gets a new one.
 * 4. The shared account with the email.
 * 5. A new account, when the email has a pending invitation to the provider's
 *    organization, or the provider creates accounts and owns the email's domain.
 *
 * Linking and creating need the provider to mark the email verified, or be
 * trusted for emails, so nobody can take over an account by registering its
 * address at the provider. Linking also needs the account to have verified
 * its email, so nobody can catch someone's first sign-in by putting their
 * address on an account of their own. A verified email then accepts every pending
 * invitation to the provider's organization, so nobody has to open the link
 * before signing in.
 *
 * Last, the account must belong to the provider's organization. Someone who
 * doesn't yet joins as a Member when the provider creates accounts and owns
 * their email's domain, whether their account is new or they already use
 * wag.run elsewhere. Anyone else is turned away.
 */
class OidcSignIn
{
    public function __construct(protected Invitations $invitations, protected ManagedAccounts $managedAccounts) {}

    /**
     * @param  array<string, mixed>  $claims
     * @param  string|null  $refreshToken  the provider's refresh token from this sign-in, kept only while the provider has delegated access, so runs can get tokens as this person
     *
     * @throws RuntimeException with a message to show on the sign-in page
     */
    public function resolveUser(OidcProvider $provider, array $claims, ?string $refreshToken = null): User
    {
        $subject = (string) $claims['sub'];
        $email = is_string($claims['email'] ?? null) ? User::normalizeEmail($claims['email']) : null;
        $emailTrusted = $email && (in_array($claims['email_verified'] ?? false, [true, 'true'], true) || $provider->trust_email);

        if (! $provider->acceptsEmail($email)) {
            throw new RuntimeException($email === null
                ? __('oidc.name_did_not_share_an', ['name' => $provider->name])
                : __('oidc.name_doesn_t_accept_this_email', ['name' => $provider->name]));
        }

        return DB::transaction(function () use ($provider, $subject, $email, $emailTrusted, $claims, $refreshToken) {
            $user = $this->linkedUser($provider, $subject) ?? $this->linkOrCreate($provider, $email, $emailTrusted, $claims);

            $this->refuseIfDeactivated($provider, $user);

            if ($emailTrusted && $email === $user->email) {
                $this->invitations->acceptAll($provider->organization_id, $user);
            }

            $this->ensureMember($provider, $user);

            OidcIdentity::query()->updateOrCreate(
                ['oidc_provider_id' => $provider->id, 'subject' => $subject],
                [
                    'user_id' => $user->id,
                    'email' => $email,
                    'last_signed_in_at' => now(),
                    ...($refreshToken !== null && $provider->delegatesAccess() ? ['refresh_token' => $refreshToken] : []),
                ],
            );

            return $user;
        });
    }

    /**
     * The user already linked to the subject. When the provider no longer
     * owns a linked shared account's email domain, the link ends: a member of
     * the organization gets their membership moved onto a managed account,
     * and anyone else is matched again from scratch.
     */
    protected function linkedUser(OidcProvider $provider, string $subject): ?User
    {
        $identity = OidcIdentity::query()->with('user')->where('oidc_provider_id', $provider->id)->where('subject', $subject)->first();
        $user = $identity?->user;

        if (! $user || $user->isManaged() || ! $this->managedAccounts->needed($provider, $user->email)) {
            return $user;
        }

        $identity->delete();

        return $user->membershipIn($provider->organization_id) ? $this->managedAccounts->moveMembership($provider, $user) : null;
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    protected function linkOrCreate(OidcProvider $provider, ?string $email, bool $emailTrusted, array $claims): User
    {
        $managed = $email ? User::query()->managedBy($provider->organization_id)->withEmail($email)->first() : null;

        if ($managed) {
            return $this->link($provider, $managed, $emailTrusted);
        }

        if ($email && $this->managedAccounts->needed($provider, $email)) {
            return $this->managedAccountFor($provider, $email, $emailTrusted, $claims);
        }

        $existing = $email ? User::query()->shared()->withEmail($email)->first() : null;

        if ($existing) {
            return $this->link($provider, $existing, $emailTrusted);
        }

        if ($emailTrusted && $this->invitations->pendingFor($provider->organization_id, $email)->isNotEmpty()) {
            // The invitation, accepted next, gives the account its roles.
            return $this->register($provider, $email, true, $claims);
        }

        if ($email === null || ! $provider->createsAccounts() || ! $provider->ownsEmail($email)) {
            throw new RuntimeException(__('oidc.there_is_no_account_for'));
        }

        // Joining the organization, next, gives the account its role.
        return $this->register($provider, $email, $emailTrusted, $claims);
    }

    /**
     * @throws RuntimeException when the user is deactivated in the provider's organization
     */
    protected function refuseIfDeactivated(OidcProvider $provider, User $user): void
    {
        if ($user->membershipIn($provider->organization_id)?->deactivated_at !== null) {
            throw new RuntimeException(__('oidc.this_account_has_been_deactivated'));
        }
    }

    /**
     * Make sure the user belongs to the provider's organization. Someone who
     * doesn't yet joins as a Member, with no workspace access, when the
     * provider creates accounts and owns their email's domain.
     *
     * @throws RuntimeException when they don't belong and can't join
     */
    protected function ensureMember(OidcProvider $provider, User $user): void
    {
        if ($user->membershipIn($provider->organization_id)) {
            return;
        }

        if (! $provider->createsAccounts() || ! $provider->ownsEmail($user->email)) {
            throw new RuntimeException(__('oidc.there_is_no_account_for'));
        }

        $user->organizations()->attach($provider->organization_id, ['role' => OrgRole::Member->value]);
        Audit::record('auth.oidc_joined', $user, metadata: ['provider' => $provider->name], label: $user->email, actor: $user, organization: $provider->organization);
    }

    /**
     * The managed account for someone at a domain the provider doesn't own:
     * their membership moved off their shared account, or a new account for a
     * pending invitation.
     *
     * @param  array<string, mixed>  $claims
     */
    protected function managedAccountFor(OidcProvider $provider, string $email, bool $emailTrusted, array $claims): User
    {
        if (! $emailTrusted) {
            throw new RuntimeException(__('oidc.name_has_not_verified_your', ['name' => $provider->name]));
        }

        $shared = User::query()->shared()->withEmail($email)->first();

        if ($shared?->membershipIn($provider->organization_id)) {
            return $this->managedAccounts->moveMembership($provider, $shared);
        }

        if ($this->invitations->pendingFor($provider->organization_id, $email)->isEmpty()) {
            throw new RuntimeException(__('oidc.there_is_no_account_for'));
        }

        return $this->managedAccounts->create($provider, $email, $this->nameFrom($claims, $email));
    }

    protected function link(OidcProvider $provider, User $user, bool $emailTrusted): User
    {
        if (! $emailTrusted) {
            throw new RuntimeException(__('oidc.name_has_not_verified_this', ['name' => $provider->name]));
        }

        // Nobody has proven they own an unverified account's email: it could
        // have been typed in by someone else, at sign-up or on the profile page.
        if (! $user->hasVerifiedEmail()) {
            throw new RuntimeException(__('oidc.an_account_already_uses_this'));
        }

        Audit::record('auth.oidc_linked', $user, metadata: ['provider' => $provider->name], label: $user->email, actor: $user, organization: $provider->organization);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    protected function register(OidcProvider $provider, string $email, bool $emailVerified, array $claims): User
    {
        $user = User::create([
            'name' => $this->nameFrom($claims, $email),
            'email' => $email,
            'password' => Str::password(40),
        ]);

        if ($emailVerified) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        Audit::record('auth.oidc_registered', $user, metadata: ['provider' => $provider->name], label: $user->email, actor: $user, organization: $provider->organization);

        return $user;
    }

    /**
     * The person's name from the provider, or the start of their email when it
     * has none. Cut to the 255 characters an account's name holds, since a
     * provider can send a longer one.
     *
     * @param  array<string, mixed>  $claims
     */
    protected function nameFrom(array $claims, string $email): string
    {
        $name = is_string($claims['name'] ?? null) ? trim($claims['name']) : '';

        return Str::substr($name !== '' ? $name : Str::before($email, '@'), 0, 255);
    }
}
