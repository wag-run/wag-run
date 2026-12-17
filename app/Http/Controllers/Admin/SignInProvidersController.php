<?php

namespace App\Http\Controllers\Admin;

use App\Enums\TwoFactorPolicy;
use App\Http\Controllers\Admin\Concerns\ManagesSignInProviders;
use App\Models\OidcDomain;
use App\Models\OidcProvider;
use App\Models\Organization;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Org settings › Sign-in options: email and password sign-in with its
 * two-factor policy, and a card for each sign-in provider. A provider's
 * settings, email domains, and delegated access are on its own page.
 */
class SignInProvidersController extends AdminController
{
    use ManagesSignInProviders;

    public function index(): Response
    {
        $organization = Organization::current();
        $newProviderId = (new OidcProvider)->newUniqueId();

        $providers = $organization->oidcProviders()
            ->withCount([
                'identities',
                'identities as ready_count' => fn ($query) => $query->whereNotNull('refresh_token'),
                'delegatedAccesses',
            ])
            ->with(['domains' => fn ($query) => $query->orderBy('domain')])
            ->orderBy('name')
            ->get();

        return $this->render('admin/sign-in-providers', __('admin.sign_in_providers.title'), [
            'passwordSignIn' => $organization->password_sign_in,
            'twoFactor' => $organization->twoFactorPolicy()->value,
            'twoFactorLabel' => $organization->twoFactorPolicy()->label(),
            'twoFactorPolicies' => array_map(fn (TwoFactorPolicy $policy): array => ['value' => $policy->value, 'label' => $policy->label()], TwoFactorPolicy::cases()),
            'peopleWithTwoFactor' => $this->peopleWithTwoFactor(),
            'providers' => $providers->map(fn (OidcProvider $provider): array => [
                'id' => $provider->id,
                'name' => $provider->name,
                'slug' => (string) str($provider->name)->slug(),
                'enabled' => $provider->enabled,
                'issuer' => $provider->issuer,
                'url' => route('admin.sign-in-provider', $provider),
                'firstDomain' => $provider->domains->first()?->domain,
                'moreDomains' => max(0, $provider->domains->count() - 1),
                'pendingDomains' => $provider->domains->contains(fn (OidcDomain $domain) => ! $domain->isVerified()),
                'createsAccounts' => $provider->createsAccounts(),
                'linkedUsers' => $provider->identities_count,
                'delegatedAccesses' => $provider->delegated_accesses_count,
                'ready' => $provider->ready_count,
            ])->values(),
            'newProvider' => [
                'id' => $newProviderId,
                'callbackUrl' => route('oidc.callback', $newProviderId),
                'createAccountsHint' => $this->createAccountsHint(null),
            ],
            'urls' => [
                'signInMethods' => route('admin.sign-in-providers.sign-in-methods'),
                'store' => route('admin.sign-in-providers.store'),
            ],
        ]);
    }

    /**
     * Save the email and password settings. Turning password sign-in off
     * is refused while it would leave someone with no way in.
     */
    public function saveSignInMethods(Request $request): RedirectResponse
    {
        $this->authorizeAdmin();

        $organization = Organization::current();
        $passwordSignIn = $request->boolean('passwordSignIn');

        if (! $passwordSignIn && $organization->password_sign_in) {
            $this->ensureMayTurnPasswordsOff($organization);
        }

        $validated = $request->validate(['twoFactor' => ['required', Rule::enum(TwoFactorPolicy::class)]]);

        $organization->password_sign_in = $passwordSignIn;
        $organization->two_factor = $validated['twoFactor'];

        if ($organization->isDirty()) {
            $changed = $organization->changedFields();
            $organization->save();
            Audit::record('organization.settings_updated', $organization, metadata: ['changed' => $changed]);
        }

        Inertia::flash('toast', ['text' => __('admin.sign_in_providers.sign_in_methods_saved'), 'variant' => 'success']);

        return back();
    }

    /**
     * Add a provider. It opens on its own page, where its email domains and
     * delegated access are set up next.
     */
    public function store(Request $request): RedirectResponse
    {
        $this->authorizeAdmin();

        [$provider] = $this->saveProvider($request, null);

        Inertia::flash('toast', ['text' => __('admin.sign_in_providers.sign_in_provider_saved'), 'variant' => 'success']);

        return redirect()->route('admin.sign-in-provider', $provider);
    }
}
