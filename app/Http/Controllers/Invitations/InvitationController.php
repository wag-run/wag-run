<?php

namespace App\Http\Controllers\Invitations;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\OidcProvider;
use App\Models\User;
use App\Services\Invitations;
use App\Services\SignInOptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * An invitation link: join a workspace or organization by signing in, by
 * creating an account, or, signed in already, by accepting.
 */
class InvitationController extends Controller
{
    use PasswordValidationRules, ProfileValidationRules;

    public function show(Request $request, string $token, SignInOptions $signInOptions): Response
    {
        $invitation = $this->invitation($token);
        $accountExists = $this->accountExists($invitation);

        if (Auth::guest() && $invitation?->isPending()) {
            // Signing in with a provider from here accepts the invitation,
            // then goes to the dashboard rather than back here.
            $request->session()->put(Invitations::SESSION_KEY, $token);

            if ($accountExists) {
                $request->session()->put('url.intended', route('invitations.show', $token));
            }
        }

        $user = $request->user();

        return Inertia::render('public/invitation', [
            'title' => __('invitations.show.title'),
            'invitation' => $invitation?->isPending() ? [
                'email' => $invitation->email,
                'target' => $invitation->workspace->name ?? $invitation->organization->name,
                'inviter' => $invitation->inviter->name ?? __('common.admin'),
            ] : null,
            'signedInEmail' => $user?->email,
            'signedInAsInvited' => $user && $invitation && Str::lower($user->email) === $invitation->email,
            'accountExists' => $accountExists,
            'passwordAllowed' => $this->passwordAllowed($invitation),
            'providers' => ($invitation ? $signInOptions->providersFor($invitation->email, $invitation->organization) : collect())
                ->map(fn (OidcProvider $provider): array => [
                    'name' => $provider->name,
                    'slug' => str($provider->name)->slug()->toString(),
                    'url' => route('oidc.redirect', $provider),
                ])
                ->values(),
            'urls' => [
                'login' => route('login'),
                'accept' => route('invitations.show.accept', $token),
                'register' => route('invitations.show.register', $token),
            ],
        ]);
    }

    public function accept(Request $request, string $token, Invitations $invitations): RedirectResponse
    {
        $invitation = $this->invitation($token);

        abort_if($invitation === null, 404);

        $invitations->accept($invitation, $request->user());

        return redirect()->route('dashboard');
    }

    public function register(Request $request, string $token, Invitations $invitations): RedirectResponse
    {
        $invitation = $this->invitation($token);

        abort_unless($invitation?->isPending() && $this->passwordAllowed($invitation) && ! $this->accountExists($invitation) && Auth::guest(), 403);

        $validated = $request->validate([
            'name' => $this->nameRules(),
            'password' => $this->passwordRules(),
        ]);

        $user = $invitations->register($invitation, $validated['name'], $validated['password']);

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('dashboard');
    }

    private function invitation(string $token): ?Invitation
    {
        return Invitation::findByToken($token)?->load(['workspace', 'organization', 'inviter']);
    }

    private function accountExists(?Invitation $invitation): bool
    {
        return $invitation && User::query()->shared()->withEmail($invitation->email)->exists();
    }

    private function passwordAllowed(?Invitation $invitation): bool
    {
        return (bool) $invitation?->organization->password_sign_in;
    }
}
