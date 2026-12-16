<?php

namespace App\Http\Controllers\Admin;

use App\Enums\OrgRole;
use App\Models\Invitation;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Invitations;
use App\Services\UserDirectory;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;

/**
 * Org settings › Users: everyone with an account in the organization,
 * inviting people, and what an admin can do to an account.
 */
class UsersController extends AdminController
{
    public function index(UserDirectory $directory): Response
    {
        $organization = Organization::current();
        $memberships = OrganizationMembership::query()->where('organization_id', $organization->id)->get()->keyBy('user_id');

        return $this->render('admin/users', __('admin.users.title'), [
            'roles' => array_map(fn (OrgRole $role): array => ['value' => $role->value, 'label' => $role->label()], OrgRole::cases()),
            'users' => $organization->users()->orderBy('name')->get()->map(function (User $user) use ($directory, $organization, $memberships): array {
                $membership = $memberships->get($user->id);
                $controlsCredentials = $directory->controlsCredentialsOf($user);

                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'managed' => $user->isManaged(),
                    'admin' => $membership?->role === OrgRole::Admin,
                    'role' => $membership?->role->label(),
                    'deactivated' => $membership?->deactivated_at !== null,
                    'canGenerateResetLink' => $organization->password_sign_in && $controlsCredentials,
                    'canResetTwoFactor' => $user->hasTwoFactorSetUp() && $controlsCredentials,
                    'urls' => [
                        'promote' => route('admin.users.promote', $user->id),
                        'demote' => route('admin.users.demote', $user->id),
                        'deactivate' => route('admin.users.deactivate', $user->id),
                        'reactivate' => route('admin.users.reactivate', $user->id),
                        'resetTwoFactor' => route('admin.users.reset-two-factor', $user->id),
                        'resetLink' => route('admin.users.reset-link', $user->id),
                        'delete' => route('admin.users.destroy', $user->id),
                    ],
                ];
            })->values(),
            'invitations' => $organization->invitations()->pending()->whereNull('workspace_id')->latest()->get()->map(fn (Invitation $invitation): array => [
                'id' => $invitation->id,
                'email' => $invitation->email,
                'role' => $invitation->org_role->label(),
                'expires' => $invitation->expires_at->diffForHumans(),
                'revokeUrl' => route('admin.users.invitations.destroy', $invitation->id),
            ])->values(),
            'resetLinkMinutes' => config('auth.passwords.users.expire'),
            'inviteUrl' => route('admin.users.invite'),
        ]);
    }

    /**
     * Invite someone, and show the invitation's link once.
     */
    public function invite(Request $request, Invitations $invitations): RedirectResponse
    {
        $this->authorizeAdmin();

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'orgRole' => ['required', Rule::enum(OrgRole::class)],
        ]);

        [, $token] = $invitations->invite(Organization::current(), $validated['email'], Auth::user(), OrgRole::from($validated['orgRole']));

        Inertia::flash('inviteLink', route('invitations.show', $token));
        Inertia::flash('toast', ['text' => __('admin.users.invitation_sent'), 'variant' => 'success']);

        return back();
    }

    public function revoke(Invitations $invitations, int $invitation): RedirectResponse
    {
        $this->authorizeAdmin();

        $invitations->revoke(Organization::current()->invitations()->findOrFail($invitation));

        Inertia::flash('toast', ['text' => __('common.invitation_revoked')]);

        return back();
    }

    public function promote(UserDirectory $directory, string $user): RedirectResponse
    {
        $this->authorizeAdmin();

        $directory->promote($this->findUser($user));

        return $this->toast(__('admin.users.user_promoted_to_organization_admin'));
    }

    public function demote(UserDirectory $directory, string $user): RedirectResponse
    {
        $this->authorizeAdmin();

        $directory->demote($this->findUser($user));

        return $this->toast(__('admin.users.user_is_now_an_organization'));
    }

    public function deactivate(UserDirectory $directory, string $user): RedirectResponse
    {
        $this->authorizeAdmin();

        $directory->deactivate($this->findUser($user), Auth::user());

        return $this->toast(__('admin.users.user_deactivated'));
    }

    public function reactivate(UserDirectory $directory, string $user): RedirectResponse
    {
        $this->authorizeAdmin();

        $directory->reactivate($this->findUser($user));

        return $this->toast(__('admin.users.user_reactivated'));
    }

    public function resetTwoFactor(DisableTwoFactorAuthentication $disable, UserDirectory $directory, string $user): RedirectResponse
    {
        $this->authorizeAdmin();

        $user = $this->findUser($user);
        abort_unless($directory->controlsCredentialsOf($user), 403);

        $disable($user);
        Audit::record('user.two_factor_reset', $user, label: $user->email);

        return $this->toast(__('admin.users.two_factor_reset_for_name', ['name' => $user->name]));
    }

    /**
     * Make a password reset link for someone and show it once.
     */
    public function resetLink(UserDirectory $directory, string $user): RedirectResponse
    {
        $this->authorizeAdmin();
        abort_unless(Organization::current()->password_sign_in, 404);

        $user = $this->findUser($user);
        abort_unless($directory->controlsCredentialsOf($user), 403);

        Inertia::flash('resetLink', ['link' => $directory->passwordResetLink($user), 'email' => $user->email]);

        return back();
    }

    public function destroy(UserDirectory $directory, string $user): RedirectResponse
    {
        $this->authorizeAdmin();

        $directory->deleteManaged($this->findUser($user));

        return $this->toast(__('admin.users.account_deleted'));
    }

    protected function findUser(string $id): User
    {
        return Organization::current()->users()->findOrFail($id);
    }

    private function toast(string $text): RedirectResponse
    {
        Inertia::flash('toast', ['text' => $text]);

        return back();
    }
}
