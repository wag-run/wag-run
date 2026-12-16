<?php

namespace App\Http\Controllers\Settings;

use App\Enums\TwoFactorPolicy;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Throwable;

/**
 * Two-factor setup from the Security page, through Fortify's actions but
 * within the organization's policy: no setup when it's turned off, and no
 * turning it off when it's required.
 *
 * Setup data and recovery codes come back as JSON, so the page fetches them
 * without a visit: a visit would reload the page, which drops setup left
 * unconfirmed.
 */
class TwoFactorController extends Controller
{
    /**
     * Start setup: a new secret, and the QR code and key to add it to an app.
     */
    public function enable(Request $request, EnableTwoFactorAuthentication $enable): JsonResponse
    {
        abort_if($this->policy() === TwoFactorPolicy::Disabled, 403);

        $user = $request->user();

        if ($user->hasEnabledTwoFactorAuthentication()) {
            return response()->json(['enabled' => true]);
        }

        $enable($user);
        $user->refresh();

        try {
            return response()->json([
                'enabled' => false,
                'qrCodeSvg' => $user->twoFactorQrCodeSvg(),
                'manualSetupKey' => decrypt($user->two_factor_secret),
            ]);
        } catch (Throwable) {
            return response()->json(['error' => __('settings.two_factor_setup_modal.failed_to_fetch_setup_data')], 500);
        }
    }

    public function confirm(Request $request, ConfirmTwoFactorAuthentication $confirm): RedirectResponse
    {
        abort_if($this->policy() === TwoFactorPolicy::Disabled, 403);

        $request->validate(['code' => ['required', 'string', 'size:6']]);

        try {
            $confirm($request->user(), $request->input('code'));
        } catch (ValidationException $exception) {
            // Fortify names its own error bag; the page reads the default one.
            throw ValidationException::withMessages($exception->errors());
        }

        return back();
    }

    public function disable(Request $request, DisableTwoFactorAuthentication $disable): RedirectResponse
    {
        abort_if($this->policy() === TwoFactorPolicy::Required, 403);

        $disable($request->user());

        return back();
    }

    public function recoveryCodes(Request $request): JsonResponse
    {
        return $this->codes($request);
    }

    public function regenerateRecoveryCodes(Request $request, GenerateNewRecoveryCodes $generate): JsonResponse
    {
        abort_unless($request->user()->hasEnabledTwoFactorAuthentication(), 404);

        $generate($request->user());

        return $this->codes($request);
    }

    private function codes(Request $request): JsonResponse
    {
        $user = $request->user()->refresh();

        abort_unless($user->hasEnabledTwoFactorAuthentication() && $user->two_factor_recovery_codes, 404);

        try {
            return response()->json(['codes' => json_decode(decrypt($user->two_factor_recovery_codes), true)]);
        } catch (Throwable) {
            return response()->json(['error' => __('settings.two_factor.failed_to_load_recovery_codes')], 500);
        }
    }

    private function policy(): ?TwoFactorPolicy
    {
        return Organization::current()?->twoFactorPolicy();
    }
}
