<?php

namespace App\Services;

use App\Enums\OrgRole;
use App\Models\OidcProvider;
use App\Models\Organization;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

/**
 * Organization-admin user management. The last active organization admin can never be
 * demoted, deactivated or deleted.
 */
class UserDirectory
{
    public function promote(User $user): void
    {
        $this->setRole($user, OrgRole::Admin);
        Audit::record('user.promoted', $user);
    }

    public function demote(User $user): void
    {
        $this->ensureNotLastAdmin($user, __('members.last_organization_admin_cannot_be_2'));
        $this->setRole($user, OrgRole::Member);
        Audit::record('user.demoted', $user);
    }

    public function deactivate(User $user, User $actor): void
    {
        if ($user->is($actor)) {
            throw ValidationException::withMessages(['user' => __('members.you_cannot_deactivate_your_own')]);
        }

        $this->ensureNotLastAdmin($user, __('members.last_organization_admin_cannot_be'));

        $this->organization()->users()->updateExistingPivot($user->id, ['deactivated_at' => now()]);
        DB::table('sessions')->where('user_id', $user->id)->delete();

        Audit::record('user.deactivated', $user);
    }

    public function reactivate(User $user): void
    {
        $this->organization()->users()->updateExistingPivot($user->id, ['deactivated_at' => null]);

        Audit::record('user.reactivated', $user);
    }

    /**
     * A one-time password-reset link an organization admin can hand to the user.
     */
    public function passwordResetLink(User $user): string
    {
        $token = Password::createToken($user);

        Audit::record('user.password_reset_link_generated', $user);

        return route('password.reset', ['token' => $token, 'email' => $user->email]);
    }

    /**
     * Whether the organization's admins may reset the user's password or
     * two-factor. On the hosted version a shared account may be the person's
     * in other organizations too, so only an organization whose provider owns
     * their email's domain, and so could reset it from their inbox anyway,
     * controls it. A managed account has neither.
     */
    public function controlsCredentialsOf(User $user): bool
    {
        if ($user->isManaged()) {
            return false;
        }

        return config('app.self_hosted')
            || $this->organization()->oidcProviders()->where('enabled', true)->with('domains')->get()->contains(fn (OidcProvider $provider) => $provider->ownsEmail($user->email));
    }

    /**
     * Delete a deactivated account managed by the organization, which has
     * nowhere else to live.
     *
     * @throws ValidationException for anyone else
     */
    public function deleteManaged(User $user): void
    {
        $organization = $this->organization();

        if ($user->managed_by_organization_id !== $organization->id || $user->isActiveIn($organization)) {
            throw ValidationException::withMessages(['user' => __('admin.users.only_deactivated_managed_accounts_can')]);
        }

        DB::table('sessions')->where('user_id', $user->id)->delete();
        $user->delete();

        Audit::record('user.deleted', null, label: $user->email);
    }

    /**
     * @throws ValidationException
     */
    public function ensureNotLastAdmin(User $user, string $message): void
    {
        $organization = Organization::current();

        if ($organization && $user->isOrgAdmin() && $organization->activeAdminCount() <= 1) {
            throw ValidationException::withMessages(['user' => $message]);
        }
    }

    protected function setRole(User $user, OrgRole $role): void
    {
        $organization = $this->organization();

        if (! $user->organizations()->whereKey($organization->id)->exists()) {
            $user->organizations()->attach($organization, ['role' => $role->value]);

            return;
        }

        $organization->users()->updateExistingPivot($user->id, ['role' => $role->value]);
    }

    protected function organization(): Organization
    {
        return Organization::current() ?? throw new \RuntimeException('The install has no organization yet.');
    }
}
