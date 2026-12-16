<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Controllers\SignInEmailController;
use App\Models\OidcProvider;
use App\Models\Organization;
use App\Services\SignInOptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Fortify's pages: signing in (email first, then the ways in for it),
 * signing up, password resets, the two-factor challenge and email
 * verification. FortifyServiceProvider points Fortify's views here.
 */
class AuthPageController extends Controller
{
    public function login(Request $request, SignInOptions $signInOptions): Response|HttpResponse
    {
        $email = $request->session()->get(SignInEmailController::SESSION_KEY);
        $options = $email ? $signInOptions->forEmail($email, $request->session()->get(SignInEmailController::ORGANIZATION_KEY)) : null;

        // The only way in is one provider: go straight there, unless the page has something to say.
        if ($options && ! $options['passwordAllowed'] && $options['providers']->count() === 1
            && ! $request->session()->has('errors') && ! $request->session()->has('status')) {
            $url = route('oidc.redirect', $options['providers']->first());

            // The provider is on another site, so a visit from a React page leaves in full.
            return $request->header('X-Inertia') ? Inertia::location($url) : redirect($url);
        }

        /** @var ?OidcProvider $claimingProvider */
        $claimingProvider = $options['claimingProvider'] ?? null;

        return Inertia::render('auth/login', [
            'title' => __('common.log_in'),
            'email' => $email,
            'status' => $request->session()->get('status'),
            'organizations' => ($options['organizations'] ?? collect())
                ->map(fn (Organization $organization): array => ['id' => $organization->id, 'name' => $organization->name])
                ->values(),
            'providers' => ($options['providers'] ?? collect())
                ->map(fn (OidcProvider $provider): array => [
                    'name' => $provider->name,
                    'slug' => str($provider->name)->slug()->toString(),
                    'url' => route('oidc.redirect', $provider),
                    'claiming' => (bool) $claimingProvider?->is($provider),
                ])
                ->values(),
            'claimed' => $claimingProvider !== null,
            'passwordAllowed' => $options['passwordAllowed'] ?? true,
            'canRegister' => ! config('app.self_hosted') || ! Organization::query()->exists(),
            'urls' => [
                'email' => route('login.email'),
                'forgetEmail' => route('login.email.destroy'),
                'organization' => route('login.organization'),
                'login' => route('login.store'),
                'forgotPassword' => Route::has('password.request') ? route('password.request') : null,
                'register' => route('register'),
            ],
        ]);
    }

    public function register(Request $request): Response|HttpResponse
    {
        if (config('app.self_hosted') && Organization::query()->exists()) {
            return redirect()->route('login');
        }

        return Inertia::render('auth/register', [
            'title' => __('auth.register.register'),
            'status' => $request->session()->get('status'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'urls' => [
                'register' => route('register.store'),
                'login' => route('login'),
            ],
        ]);
    }

    public function forgotPassword(Request $request): Response
    {
        return Inertia::render('auth/forgot-password', [
            'title' => __('auth.forgot_password.forgot_password'),
            'status' => $request->session()->get('status'),
            'urls' => [
                'email' => route('password.email'),
                'login' => route('login'),
            ],
        ]);
    }

    public function resetPassword(Request $request): Response
    {
        return Inertia::render('auth/reset-password', [
            'title' => __('auth.reset_password.reset_password'),
            'status' => $request->session()->get('status'),
            'token' => (string) $request->route('token'),
            'email' => (string) $request->query('email', ''),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'urls' => [
                'update' => route('password.update'),
            ],
        ]);
    }

    public function twoFactorChallenge(): Response
    {
        return Inertia::render('auth/two-factor-challenge', [
            'title' => __('common.two_factor_authentication'),
            'urls' => [
                'challenge' => route('two-factor.login.store'),
            ],
        ]);
    }

    public function verifyEmail(Request $request): Response
    {
        return Inertia::render('auth/verify-email', [
            'title' => __('auth.verify_email.email_verification'),
            'linkSent' => $request->session()->get('status') === 'verification-link-sent',
            'urls' => [
                'send' => route('verification.send'),
                'logout' => route('logout'),
            ],
        ]);
    }
}
