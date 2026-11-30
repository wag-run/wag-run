<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Switches to an organization where the person has another account at the
 * same email, such as one an organization manages: signs them out, then
 * starts that organization's sign-in with their email.
 */
class SignInElsewhereController extends Controller
{
    public function __invoke(Request $request, Organization $organization): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless($user->otherAccountOrganizations()->contains(fn (array $entry) => $entry['organization']->is($organization)), 404);

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put(SignInEmailController::SESSION_KEY, $user->email);
        $request->session()->put(SignInEmailController::ORGANIZATION_KEY, $organization->id);

        return redirect()->route('login');
    }
}
