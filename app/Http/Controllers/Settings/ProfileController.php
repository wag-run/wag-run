<?php

namespace App\Http\Controllers\Settings;

use App\Concerns\ProfileValidationRules;
use App\Livewire\Actions\Logout;
use App\Models\Organization;
use App\Services\UserDirectory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends SettingsController
{
    use ProfileValidationRules;

    public function edit(Request $request): Response
    {
        $user = $request->user();

        return $this->render('settings/profile', __('settings.profile.title'), [
            'name' => $user->name,
            'email' => $user->email,
            'managedBy' => $user->isManaged() ? $user->managingOrganization->name : null,
            'hasUnverifiedEmail' => $user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail(),
            'verificationLinkSent' => $request->session()->get('status') === 'verification-link-sent',
            'canDeleteAccount' => $this->canDeleteAccount($request),
            'urls' => [
                'update' => route('profile.update'),
                'destroy' => route('profile.destroy'),
                'sendVerification' => route('verification.send'),
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();

        if (config('fortify.lowercase_usernames')) {
            $request->merge(['email' => Str::lower((string) $request->input('email'))]);
        }

        $user->fill($request->validate($this->profileRules($user->id, $user->managed_by_organization_id)));

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        Inertia::flash('toast', ['text' => __('settings.profile.profile_updated'), 'variant' => 'success']);

        return back();
    }

    /**
     * Delete the person's own account and sign them out.
     */
    public function destroy(Request $request, Logout $logout, UserDirectory $directory): RedirectResponse
    {
        // A managed account belongs to its organization, whose admins remove it.
        abort_unless(Organization::allowsAccountDeletion() && ! $request->user()->isManaged(), 403);

        $directory->ensureNotLastAdmin($request->user(), __('settings.delete_user_modal.you_are_the_last_organization'));

        tap($request->user(), $logout(...))->delete();

        return redirect('/');
    }

    /**
     * Whether the person may delete their own account: not when the organization
     * turned that off or manages the account, nor before they've verified their email.
     */
    private function canDeleteAccount(Request $request): bool
    {
        $user = $request->user();

        return Organization::allowsAccountDeletion()
            && ! $user->isManaged()
            && (! $user instanceof MustVerifyEmail || $user->hasVerifiedEmail());
    }
}
