<?php

namespace App\Listeners;

use App\Models\OidcProvider;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Request;

/**
 * Keeps in the session how the user signed in, so entering an organization
 * can check its own rules against it ({@see EnsureSignInAllowedHere}).
 *
 * A sign-in through a provider is remembered, so the browser also keeps a
 * cookie naming the provider, for as long as the "remember me" cookie lasts.
 * A session restored from the "remember me" cookie counts as a sign-in
 * through that provider while that cookie is for the same user and the same
 * "remember me" token, which signing out replaces. Any other restored
 * session counts as a password sign-in, which it started as.
 */
class RememberSignInMethod
{
    public const SESSION_KEY = 'auth.signed_in_with';

    public const COOKIE = 'wag_signed_in_with';

    public function handle(Login $event): void
    {
        $guard = Auth::guard($event->guard);

        if (! $event->user instanceof User || ! Request::hasSession()) {
            return;
        }

        if ($guard instanceof SessionGuard && $guard->viaRemember()) {
            $providerId = $this->rememberedProvider($event->user);

            if ($providerId !== null) {
                Request::session()->put(self::SESSION_KEY, ['method' => 'oidc', 'provider_id' => $providerId]);
            }

            return;
        }

        $provider = Request::route('provider');

        if (Request::route()?->getName() === 'oidc.callback' && $provider instanceof OidcProvider) {
            Request::session()->put(self::SESSION_KEY, ['method' => 'oidc', 'provider_id' => $provider->id]);
            $this->rememberProvider($event->user, $provider, $guard);

            return;
        }

        Request::session()->put(self::SESSION_KEY, ['method' => 'password']);
        Cookie::queue(Cookie::forget(self::COOKIE));
    }

    /**
     * Keep the provider in a cookie that expires with the "remember me" one
     * the guard just queued.
     */
    protected function rememberProvider(User $user, OidcProvider $provider, mixed $guard): void
    {
        $recaller = $guard instanceof SessionGuard ? Cookie::queued($guard->getRecallerName()) : null;
        $token = $user->getRememberToken();

        if ($recaller === null || ! is_string($token)) {
            return;
        }

        Cookie::queue(self::COOKIE, (string) json_encode([
            'user' => $user->getAuthIdentifier(),
            'provider' => $provider->id,
            'token' => hash('sha256', $token),
        ]), intdiv(max(0, $recaller->getExpiresTime() - time()), 60));
    }

    /**
     * The provider the cookie names, if it is for this user and their current
     * "remember me" token.
     */
    protected function rememberedProvider(User $user): ?string
    {
        $cookie = Request::cookie(self::COOKIE);
        $remembered = is_string($cookie) ? json_decode($cookie, true) : null;
        $token = $user->getRememberToken();

        if (! is_array($remembered)
            || ! is_string($token)
            || ($remembered['user'] ?? null) !== $user->getAuthIdentifier()
            || ! is_string($remembered['token'] ?? null)
            || ! hash_equals(hash('sha256', $token), $remembered['token'])
            || ! is_string($remembered['provider'] ?? null)) {
            return null;
        }

        return $remembered['provider'];
    }
}
