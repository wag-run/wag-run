<?php

namespace App\Http\Controllers\Admin;

use App\Enums\DelegatedAccessMethod;
use App\Http\Controllers\Admin\Concerns\ManagesSignInProviders;
use App\Models\DelegatedAccess;
use App\Models\OidcDomain;
use App\Models\OidcProvider;
use App\Models\Organization;
use App\Models\Workflow;
use App\Support\Audit;
use App\Support\DnsTxtLookup;
use App\Support\OidcClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * One sign-in provider's page, under Org settings › Sign-in options: its
 * settings (edited in a dialog), its email domains, and its delegated
 * access, one section under another. The switch beside its name turns it
 * on or off.
 */
class SignInProviderController extends AdminController
{
    use ManagesSignInProviders;

    /**
     * How many workflows use each delegated access entry, once worked out.
     *
     * @var array<string, int>|null
     */
    private ?array $usage = null;

    public function show(string $provider): Response
    {
        $this->authorizeAdmin();

        $provider = $this->findProvider($provider);
        $provider->load(['domains' => fn ($query) => $query->orderBy('domain')]);
        $selfHosted = (bool) config('app.self_hosted');

        return $this->render('admin/sign-in-provider', $provider->name, [
            'selfHosted' => $selfHosted,
            'provider' => [
                'id' => $provider->id,
                'name' => $provider->name,
                'enabled' => $provider->enabled,
                'issuer' => $provider->issuer,
                'clientId' => $provider->client_id,
                'scopes' => $provider->scopes,
                'createsAccounts' => $provider->createsAccounts(),
                'trustEmail' => $provider->trust_email,
                'callbackUrl' => route('oidc.callback', $provider),
            ],
            'form' => [
                'name' => $provider->name,
                'issuer' => $provider->issuer,
                'clientId' => $provider->client_id,
                'scopes' => $provider->scopes,
                'allowRegistration' => $provider->allow_registration,
                'trustEmail' => $provider->trust_email,
            ],
            'canCreateAccounts' => $this->canCreateAccounts($provider),
            'createAccountsHint' => $this->createAccountsHint($provider),
            'domains' => $provider->domains->map(fn (OidcDomain $domain): array => [
                'id' => $domain->id,
                'domain' => $domain->domain,
                'verified' => $domain->isVerified(),
                'recordMissingSince' => $domain->isVerified() ? $domain->record_missing_since?->toFormattedDateString() : null,
                'verificationRemovedOn' => $domain->isVerified() ? $domain->verificationRemovedOn()?->toFormattedDateString() : null,
                'txtRecordName' => $domain->isVerified() ? null : $domain->txtRecordName(),
                'txtRecordValue' => $domain->isVerified() ? null : $domain->txtRecordValue(),
                'checkUrl' => route('admin.sign-in-provider.domains.check', [$provider, $domain->id]),
                'deleteUrl' => route('admin.sign-in-provider.domains.destroy', [$provider, $domain->id]),
            ])->values(),
            'delegatedAccess' => $this->delegatedAccess($provider),
            'urls' => [
                'back' => route('admin.sign-in-providers'),
                'update' => route('admin.sign-in-provider.update', $provider),
                'enabled' => route('admin.sign-in-provider.enabled', $provider),
                'test' => route('admin.sign-in-provider.test', $provider),
                'delete' => route('admin.sign-in-provider.destroy', $provider),
                'addDomain' => route('admin.sign-in-provider.domains.store', $provider),
            ],
        ]);
    }

    public function update(Request $request, string $provider): RedirectResponse
    {
        $this->authorizeAdmin();

        $this->saveProvider($request, $this->findProvider($provider));

        Inertia::flash('toast', ['text' => __('admin.sign_in_providers.sign_in_provider_saved'), 'variant' => 'success']);

        return back();
    }

    /**
     * The switch beside the provider's name turns it on or off at once.
     * Turning it off is refused while it is the only way in for someone in
     * the organization.
     */
    public function setEnabled(Request $request, string $provider): RedirectResponse
    {
        $this->authorizeAdmin();

        $provider = $this->findProvider($provider);
        $value = $request->boolean('enabled');

        if ($value === $provider->enabled) {
            return back();
        }

        $stranded = $value ? collect() : $this->peopleWithoutAWayIn(leavingOut: $provider);

        if ($stranded->isNotEmpty()) {
            Inertia::flash('toast', ['text' => $this->strandedMessage($stranded), 'variant' => 'danger']);

            return back()->withErrors(['enabled' => $this->strandedMessage($stranded)]);
        }

        $provider->update(['enabled' => $value]);
        Audit::record('oidc_provider.updated', $provider, metadata: ['changed' => ['enabled']]);

        Inertia::flash('toast', ['text' => $value
            ? __('admin.sign_in_providers.name_is_enabled', ['name' => $provider->name])
            : __('admin.sign_in_providers.name_is_off', ['name' => $provider->name])]);

        return back();
    }

    /**
     * Check that the provider answers with a valid discovery document.
     */
    public function test(OidcClient $client, string $provider): RedirectResponse
    {
        $this->authorizeAdmin();

        $provider = $this->findProvider($provider);

        try {
            $client->discover($provider);
            Inertia::flash('toast', ['text' => __('admin.sign_in_providers.name_answered_with_a_valid', ['name' => $provider->name]), 'variant' => 'success']);
        } catch (RuntimeException $exception) {
            Inertia::flash('toast', ['text' => $exception->getMessage(), 'variant' => 'danger']);
        }

        return back();
    }

    public function destroy(string $provider): RedirectResponse
    {
        $this->authorizeAdmin();

        $provider = $this->findProvider($provider);
        $stranded = $provider->enabled ? $this->peopleWithoutAWayIn(leavingOut: $provider) : collect();

        if ($stranded->isNotEmpty()) {
            Inertia::flash('toast', ['text' => $this->strandedMessage($stranded), 'variant' => 'danger']);

            return back();
        }

        $provider->delete();
        Audit::record('oidc_provider.deleted', $provider);

        return redirect()->route('admin.sign-in-providers');
    }

    public function addDomain(Request $request, string $provider): RedirectResponse
    {
        $this->authorizeAdmin();

        $organization = Organization::current();
        $provider = $this->findProvider($provider);
        $request->merge(['newDomain' => OidcDomain::normalize((string) $request->input('newDomain'))]);

        $newDomain = $request->validate([
            'newDomain' => ['required', 'string', 'max:253', 'regex:/^(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/'],
        ], [
            'newDomain.required' => __('admin.sign_in_providers.enter_a_domain_such_as'),
            'newDomain.regex' => __('admin.sign_in_providers.enter_a_domain_such_as'),
        ])['newDomain'];

        $existing = $organization->oidcDomains()->with('provider')->where('domain', $newDomain)->first();

        if (! $existing && (new OidcDomain(['organization_id' => $organization->id, 'domain' => $newDomain]))->isVerifiedElsewhere()) {
            throw ValidationException::withMessages(['newDomain' => __('admin.sign_in_providers.another_organization_has_verified', ['domain' => $newDomain])]);
        }

        if ($existing) {
            throw ValidationException::withMessages(['newDomain' => __('admin.sign_in_providers.domain_already_belongs_to_name', ['domain' => $existing->domain, 'name' => $existing->provider->name])]);
        }

        // A provider with domains accepts only emails on them, so a new
        // domain can leave people out. It's added, checked, and taken back
        // if it would leave anyone new with no way in.
        $strandedBefore = $this->peopleWithoutAWayIn();

        DB::beginTransaction();
        $domain = $provider->domains()->create(['organization_id' => $organization->id, 'domain' => $newDomain]);
        $newlyStranded = $this->peopleWithoutAWayIn()->whereNotIn('id', $strandedBefore->pluck('id'));

        if ($newlyStranded->isNotEmpty()) {
            DB::rollBack();

            throw ValidationException::withMessages(['newDomain' => $this->strandedMessage($newlyStranded->values())]);
        }

        DB::commit();
        Audit::record('oidc_provider.domain_added', $domain, metadata: ['provider' => $provider->name], label: $domain->domain);

        return back();
    }

    /**
     * Look up the domain's TXT record and mark it verified when it holds the
     * expected value.
     */
    public function checkDomain(DnsTxtLookup $dns, string $provider, string $domain): RedirectResponse
    {
        $this->authorizeAdmin();

        $domain = Organization::current()->oidcDomains()->with('provider')->findOrFail($domain);

        if ($domain->isVerified()) {
            return back();
        }

        if ($domain->isVerifiedElsewhere()) {
            throw ValidationException::withMessages(['verify' => __('admin.sign_in_providers.another_organization_has_verified', ['domain' => $domain->domain])]);
        }

        if (! in_array($domain->txtRecordValue(), $dns->records($domain->txtRecordName()) ?? [], true)) {
            throw ValidationException::withMessages(['verify' => __('admin.sign_in_providers.not_found_yet_dns_changes')]);
        }

        $domain->update(['verified_at' => now()]);
        Audit::record('oidc_provider.domain_verified', $domain, metadata: ['provider' => $domain->provider->name], label: $domain->domain);

        Inertia::flash('toast', ['text' => __('admin.sign_in_providers.domain_verified', ['domain' => $domain->domain]), 'variant' => 'success']);

        return back();
    }

    public function deleteDomain(string $provider, string $domain): RedirectResponse
    {
        $this->authorizeAdmin();

        $domain = Organization::current()->oidcDomains()->with('provider')->findOrFail($domain);
        $domain->delete();
        Audit::record('oidc_provider.domain_deleted', $domain, metadata: ['provider' => $domain->provider->name], label: $domain->domain);

        $provider = $domain->provider;

        if ($provider->allow_registration && ! $provider->domains()->exists()) {
            $provider->update(['allow_registration' => false]);
            Audit::record('oidc_provider.updated', $provider, metadata: ['changed' => ['allow_registration']]);
            Inertia::flash('toast', ['text' => __('admin.sign_in_providers.name_no_longer_creates_accounts', ['name' => $provider->name])]);
        }

        return back();
    }

    /**
     * The provider's Delegated access section: the services runs may call
     * as the members who sign in with it.
     *
     * @return array<string, mixed>
     */
    private function delegatedAccess(OidcProvider $provider): array
    {
        $entries = $provider->delegatedAccesses()->orderBy('name')->get();
        $identities = $provider->identities();
        $organization = Organization::current();

        return [
            'entries' => $entries->map(fn (DelegatedAccess $entry): array => [
                'id' => $entry->id,
                'name' => $entry->name,
                'description' => $entry->description,
                'method' => $entry->method->value,
                'methodLabel' => $entry->method->label(),
                'addresses' => $entry->addressList(),
                'audience' => $entry->audience,
                'resource' => $entry->resource,
                'scopes' => $entry->scopes,
                'workspaceIds' => $entry->workspace_ids === null ? null : array_map('strval', $entry->workspace_ids),
                'used' => $this->delegatedAccessUsage($organization)[$entry->id] ?? 0,
                'updateUrl' => route('admin.delegated-access.update', [$provider, $entry->id]),
                'deleteUrl' => route('admin.delegated-access.destroy', [$provider, $entry->id]),
            ])->values(),
            'readiness' => [
                'ready' => (clone $identities)->whereNotNull('refresh_token')->count(),
                'total' => $identities->count(),
            ],
            'workspaces' => $organization->workspaces()->orderBy('name')->get(['id', 'name'])
                ->map(fn ($workspace): array => ['id' => (string) $workspace->id, 'name' => $workspace->name])
                ->values(),
            'methods' => array_map(fn (DelegatedAccessMethod $method): array => [
                'value' => $method->value,
                'label' => $method->label(),
                'help' => $method->help(),
                'usesAudience' => $method->usesAudience(),
            ], DelegatedAccessMethod::cases()),
            'storeUrl' => route('admin.delegated-access.store', $provider),
            'tryUrl' => route('admin.delegated-access.try', $provider),
        ];
    }

    /**
     * How many of the organization's workflows use each entry, by id.
     *
     * @return array<string, int>
     */
    private function delegatedAccessUsage(Organization $organization): array
    {
        return $this->usage ??= (function () use ($organization): array {
            $counts = [];
            $workflows = Workflow::query()->whereIn('workspace_id', $organization->workspaces()->select('id'))->with('publishedVersion')->get();

            foreach ($workflows as $workflow) {
                foreach (array_unique(array_filter(array_map(fn (string $id) => DelegatedAccess::idFromReference($id), $workflow->credentialIds()))) as $entryId) {
                    $counts[$entryId] = ($counts[$entryId] ?? 0) + 1;
                }
            }

            return $counts;
        })();
    }
}
