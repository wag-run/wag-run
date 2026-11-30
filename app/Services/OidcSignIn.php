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
 * 1. A user already linked to the provider's subject signs in.
 * 2. Otherwise the organization's managed account for the email is linked.
 * 3. Otherwise, on the hosted version, when the provider doesn't own the
 *    email's domain, the person gets an account managed by the provider's
 *    organization ({@see ManagedAccounts}), never their shared one, so one
 *    organization's provider can't reach the account they use elsewhere:
 *    a member of the organization has their membership moved onto it, and
 *    someone with a pending invitation gets a new one.
 * 4. Otherwise a shared user whose email matches is linked.
 * 5. Otherwise, when the email has a pending invitation to the provider's
 *    organization, a shared account is created for it.
 * 6. Otherwise, when the provider creates accounts (its switch is on and it has
 *    email domains), a new organization Member is created with no workspace access.
 *
 * Linking and creating need the provider to mark the email verified, or be
 * trusted for emails, so nobody can take over an account by registering its
 * address at the provider. A verified email then accepts every pending
 * invitation to the provider's organization, so nobody has to open the link
 * before signing in.
 *
 * A provider that has stopped owning a linked shared account's domain no
 * longer reaches it: the person's membership is moved onto a managed account.
 */
class OidcSignIn
{
    public function __construct(protected Invitations $invitations, protected ManagedAccounts $managedAccounts) {}

    /**
     * @param  array<string, mixed>  $claims
     *
     * @throws RuntimeException with a message to show on the sign-in page
     */
    public function resolveUser(OidcProvider $provider, array $claims): User
    {
        $subject = (string) $claims['sub'];
        $email = is_string($claims['email'] ?? null) ? Str::lower(trim($claims['email'])) : null;
        $emailTrusted = $email && (in_array($claims['email_verified'] ?? false, [true, 'true'], true) || $provider->trust_email);

        if (! $provider->acceptsEmail($email)) {
            throw new RuntimeException(__('oidc.name_doesn_t_accept_this_email', ['name' => $provider->name]));
        }

        $identity = OidcIdentity::query()->with('user')->where('oidc_provider_id', $provider->id)->where('subject', $subject)->first();

        return DB::transaction(function () use ($provider, $identity, $subject, $email, $emailTrusted, $claims) {
            $user = $identity?->user;

            if ($user && ! $user->isManaged() && $this->managedAccounts->needed($provider, $user->email)) {
                $identity->delete();
                $user = $user->membershipIn($provider->organization_id) ? $this->managedAccounts->moveMembership($provider, $user) : null;
            }

            $user ??= $this->linkOrCreate($provider, $email, $emailTrusted, $claims);

            if ($user->membershipIn($provider->organization_id)?->deactivated_at !== null) {
                throw new RuntimeException(__('oidc.this_account_has_been_deactivated'));
            }

            if ($emailTrusted && $email === Str::lower($user->email)) {
                $this->invitations->acceptAll($provider->organization_id, $user);
            }

            if (! $user->isActiveIn($provider->organization_id)) {
                throw new RuntimeException(__('oidc.this_account_has_been_deactivated'));
            }

            OidcIdentity::query()->updateOrCreate(
                ['oidc_provider_id' => $provider->id, 'subject' => $subject],
                ['user_id' => $user->id, 'email' => $email, 'last_signed_in_at' => now()],
            );

            return $user;
        });
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    protected function linkOrCreate(OidcProvider $provider, ?string $email, bool $emailTrusted, array $claims): User
    {
        $managed = $email ? User::query()->managedBy($provider->organization_id)->whereRaw('lower(email) = ?', [$email])->first() : null;

        if ($managed) {
            return $this->link($provider, $managed, $emailTrusted);
        }

        if ($email && $this->managedAccounts->needed($provider, $email)) {
            return $this->managedAccountFor($provider, $email, $emailTrusted, $claims);
        }

        $existing = $email ? User::query()->shared()->whereRaw('lower(email) = ?', [$email])->first() : null;

        if ($existing) {
            return $this->link($provider, $existing, $emailTrusted);
        }

        if ($emailTrusted && $this->invitations->pendingFor($provider->organization_id, $email)->isNotEmpty()) {
            // The invitation, accepted next, gives the account its roles.
            return $this->register($provider, $email, true, $claims);
        }

        if (! $provider->createsAccounts() || ! $provider->ownsEmail($email)) {
            throw new RuntimeException(__('oidc.there_is_no_account_for'));
        }

        if (! $email) {
            throw new RuntimeException(__('oidc.name_did_not_share_an', ['name' => $provider->name]));
        }

        $user = $this->register($provider, $email, $emailTrusted, $claims);

        $user->organizations()->attach($provider->organization_id, ['role' => OrgRole::Member->value]);

        return $user;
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

        $shared = User::query()->shared()->whereRaw('lower(email) = ?', [$email])->first();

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
