<?php

namespace App\Http\Controllers\Settings;

use App\Actions\Logout;
use App\Concerns\ProfileValidationRules;
use App\Models\Organization;
use App\Notifications\ConfirmEmailChangeNotification;
use App\Services\UserDirectory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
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
            'pendingEmail' => $user->pending_email,
            'managedBy' => $user->isManaged() ? $user->managingOrganization->name : null,
            'hasUnverifiedEmail' => $user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail(),
            'verificationLinkSent' => $request->session()->get('status') === 'verification-link-sent',
            'canDeleteAccount' => $this->canDeleteAccount($request),
            'urls' => [
                'update' => route('profile.update'),
                'destroy' => route('profile.destroy'),
                'cancelEmailChange' => route('profile.email.cancel'),
                'sendVerification' => route('verification.send'),
            ],
        ]);
    }

    /**
     * Save the name. A new email is kept aside as pending, and a link sent to
     * it makes the change: the account keeps its old email until then, so
     * nobody can take an address they can't read.
     */
    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();

        if (config('fortify.lowercase_usernames')) {
            $request->merge(['email' => Str::lower((string) $request->input('email'))]);
        }

        $validated = $request->validate($this->profileRules($user->id, $user->managed_by_organization_id));
        $emailChanged = Str::lower($validated['email']) !== Str::lower($user->email);

        $user->name = $validated['name'];
        $user->pending_email = $emailChanged ? $validated['email'] : null;
        $user->save();

        if ($emailChanged) {
            Notification::route('mail', $user->pending_email)->notify(new ConfirmEmailChangeNotification($user));
        }

        Inertia::flash('toast', [
            'text' => $emailChanged ? __('settings.profile.profile_updated_check_email', ['email' => $user->pending_email]) : __('settings.profile.profile_updated'),
            'variant' => 'success',
        ]);

        return back();
    }

    /**
     * Make the email change the link in {@see ConfirmEmailChangeNotification}
     * was sent for. Opening it proves the address is theirs, so it counts as
     * verified. The address is checked again, since another account may have
     * taken it in the meantime.
     */
    public function confirmEmail(Request $request, string $id, string $hash): RedirectResponse
    {
        $user = $request->user();

        abort_unless($user->getKey() === $id && $user->pending_email !== null && hash_equals(sha1($user->pending_email), $hash), 403);

        $taken = Validator::make(['email' => $user->pending_email], ['email' => $this->emailRules($user->id, $user->managed_by_organization_id)])->fails();

        if ($taken) {
            $user->forceFill(['pending_email' => null])->save();
            Inertia::flash('toast', ['text' => __('settings.profile.another_account_now_uses_this'), 'variant' => 'danger']);

            return redirect()->route('profile.edit');
        }

        $user->forceFill([
            'email' => $user->pending_email,
            'email_verified_at' => now(),
            'pending_email' => null,
        ])->save();

        Inertia::flash('toast', ['text' => __('settings.profile.email_changed'), 'variant' => 'success']);

        return redirect()->route('profile.edit');
    }

    /** Drop a pending email change; the link sent for it stops working. */
    public function cancelEmailChange(Request $request): RedirectResponse
    {
        $request->user()->forceFill(['pending_email' => null])->save();

        Inertia::flash('toast', ['text' => __('settings.profile.email_change_cancelled')]);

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
