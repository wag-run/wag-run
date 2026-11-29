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
 * 2. Otherwise a user whose email matches is linked, but only when the
 *    provider marks the email verified or is trusted for emails, so nobody
 *    can take over an account by registering its address at the provider.
 *    On the hosted version the email must also be on one of the provider's
 *    verified domains, so one organization's provider can't speak for
 *    another's people.
 * 3. Otherwise, when the email has a pending invitation to the provider's
 *    organization, an account is created for it. On the hosted version, a
 *    provider that doesn't own the email's domain can only do this for
 *    someone who opened the invitation link in this browser, so an
 *    organization can't create accounts at addresses it doesn't control.
 * 4. Otherwise, when the provider creates accounts (its switch is on and it has
 *    email domains), a new organization Member is created with no workspace access.
 *
 * A verified email then accepts every pending invitation to the provider's
 * organization, so nobody has to open the link before signing in.
 */
class OidcSignIn
{
    public function __construct(protected Invitations $invitations) {}

    /**
     * @param  array<string, mixed>  $claims
     * @param  string|null  $invitationToken  the token of an invitation opened in this browser
     *
     * @throws RuntimeException with a message to show on the sign-in page
     */
    public function resolveUser(OidcProvider $provider, array $claims, ?string $invitationToken = null): User
    {
        $subject = (string) $claims['sub'];
        $email = is_string($claims['email'] ?? null) ? Str::lower(trim($claims['email'])) : null;
        $emailTrusted = $email && (in_array($claims['email_verified'] ?? false, [true, 'true'], true) || $provider->trust_email);

        if (! $provider->acceptsEmail($email)) {
            throw new RuntimeException(__('oidc.name_doesn_t_accept_this_email', ['name' => $provider->name]));
        }

        $identity = OidcIdentity::query()->with('user')->where('oidc_provider_id', $provider->id)->where('subject', $subject)->first();

        return DB::transaction(function () use ($provider, $identity, $subject, $email, $emailTrusted, $claims, $invitationToken) {
            $user = $identity->user ?? $this->linkOrCreate($provider, $subject, $email, $emailTrusted, $claims, $invitationToken);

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
    protected function linkOrCreate(OidcProvider $provider, string $subject, ?string $email, bool $emailTrusted, array $claims, ?string $invitationToken): User
    {
        $existing = $email ? User::query()->whereRaw('lower(email) = ?', [$email])->first() : null;

        if ($existing) {
            if (! $emailTrusted || (! config('app.self_hosted') && ! $provider->ownsEmail($email))) {
                throw new RuntimeException(__('oidc.name_has_not_verified_this', ['name' => $provider->name]));
            }

            Audit::record('auth.oidc_linked', $existing, metadata: ['provider' => $provider->name], label: $existing->email, actor: $existing, organization: $provider->organization);

            return $existing;
        }

        if ($emailTrusted && $this->invitations->pendingFor($provider->organization_id, $email)->isNotEmpty()) {
            if (! config('app.self_hosted') && ! $provider->ownsEmail($email) && ! $this->invitations->followed($invitationToken, $provider->organization_id, $email)) {
                throw new RuntimeException(__('oidc.open_the_invitation_sent_to', ['email' => $email]));
            }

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
     * @param  array<string, mixed>  $claims
     */
    protected function register(OidcProvider $provider, string $email, bool $emailVerified, array $claims): User
    {
        $user = User::create([
            'name' => is_string($claims['name'] ?? null) && $claims['name'] !== '' ? $claims['name'] : Str::before($email, '@'),
            'email' => $email,
            'password' => Str::password(40),
        ]);

        if ($emailVerified) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        Audit::record('auth.oidc_registered', $user, metadata: ['provider' => $provider->name], label: $user->email, actor: $user, organization: $provider->organization);

        return $user;
    }
}
