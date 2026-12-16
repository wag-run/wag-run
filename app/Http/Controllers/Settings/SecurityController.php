<?php

namespace App\Http\Controllers\Settings;

use App\Concerns\PasswordValidationRules;
use App\Enums\TwoFactorPolicy;
use App\Models\Organization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;

/** The person's password and two-factor authentication. */
class SecurityController extends SettingsController
{
    use PasswordValidationRules;

    public function edit(Request $request, DisableTwoFactorAuthentication $disableTwoFactorAuthentication): Response
    {
        abort_unless($this->canManagePassword(), 404);

        $user = $request->user();
        $policy = Organization::current()?->twoFactorPolicy();
        $canManageTwoFactor = Features::canManageTwoFactorAuthentication() && $policy !== TwoFactorPolicy::Disabled;

        // Setup left unfinished starts over next time.
        if ($canManageTwoFactor && Fortify::confirmsTwoFactorAuthentication() && is_null($user->two_factor_confirmed_at)) {
            $disableTwoFactorAuthentication($user);
        }

        return $this->render('settings/security', __('settings.security.title'), [
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'canManageTwoFactor' => $canManageTwoFactor,
            'twoFactorEnabled' => $canManageTwoFactor && $user->hasEnabledTwoFactorAuthentication(),
            'twoFactorRequired' => $policy === TwoFactorPolicy::Required,
            'requiresConfirmation' => Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm'),
            'organizationName' => Organization::current()?->name,
            'urls' => [
                'password' => route('security.password'),
                'enableTwoFactor' => route('settings.two-factor.enable'),
                'confirmTwoFactor' => route('settings.two-factor.confirm'),
                'disableTwoFactor' => route('settings.two-factor.disable'),
                'recoveryCodes' => route('settings.two-factor.recovery-codes'),
                'regenerateRecoveryCodes' => route('settings.two-factor.regenerate-recovery-codes'),
            ],
        ]);
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        abort_unless($this->canManagePassword(), 404);

        $validated = $request->validate([
            'current_password' => $this->currentPasswordRules(),
            'password' => $this->passwordRules(),
        ]);

        $request->user()->update(['password' => $validated['password']]);

        Inertia::flash('toast', ['text' => __('settings.security.password_updated'), 'variant' => 'success']);

        return back();
    }
}
