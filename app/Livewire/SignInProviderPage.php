<?php

namespace App\Livewire;

use App\Enums\TwoFactorPolicy;
use App\Models\OidcDomain;
use App\Models\OidcIdentity;
use App\Models\OidcProvider;
use App\Models\Organization;
use App\Models\User;
use App\Support\Audit;
use App\Support\DnsTxtLookup;
use App\Support\OidcClient;
use Closure;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use RuntimeException;

/**
 * The base of the Sign-in options page and a sign-in provider's own page,
 * with what they share:
 * the provider form, its email domains, and the checks that keep everyone
 * in the organization with a way to sign in.
 *
 * A page says what happens after a provider is saved or deleted.
 */
abstract class SignInProviderPage extends Component
{
    /**
     * After the provider form saves: the list closes its dialog (and opens a
     * new provider's page), a provider's page shows what was saved.
     */
    abstract protected function providerSaved(OidcProvider $provider, bool $creating): void;

    abstract protected function providerDeleted(): void;

    #[Locked]
    public ?string $editingId = null;

    /**
     * The ID a new provider is saved with. It's picked before saving, because
     * the redirect URI carries it and the form shows that URI to register
     * with the provider.
     */
    #[Locked]
    public ?string $newProviderId = null;

    public string $name = '';

    public string $issuer = '';

    public string $clientId = '';

    public string $clientSecret = '';

    public string $scopes = 'openid email profile';

    public bool $enabled = true;

    public bool $allowRegistration = false;

    public bool $trustEmail = false;

    /**
     * The provider whose email domains are shown.
     */
    #[Locked]
    public ?string $domainsProviderId = null;

    public bool $addingDomain = false;

    /**
     * The domain whose verification steps are shown (hosted only).
     */
    #[Locked]
    public ?string $verifyingDomainId = null;

    public string $newDomain = '';

    public bool $passwordSignIn = true;

    public string $twoFactor = 'optional';

    #[Computed]
    public function peopleWithTwoFactor(): int
    {
        return Organization::current()->users()->whereNotNull('two_factor_confirmed_at')->count();
    }

    /**
     * Save the sign-in methods form. Turning password sign-in off needs an
     * enabled provider that the admin has signed in with themselves, so they
     * know it works, and that leaves nobody in the organization without a way
     * in ({@see peopleWithoutAWayIn()}).
     */
    public function saveSignInMethods(): void
    {
        $this->authorize('org-admin');

        $organization = Organization::current();

        if (! $this->passwordSignIn && $organization->password_sign_in && ! $this->mayTurnPasswordsOff($organization)) {
            return;
        }

        $this->validate(['twoFactor' => ['required', Rule::enum(TwoFactorPolicy::class)]]);

        $organization->password_sign_in = $this->passwordSignIn;
        $organization->two_factor = $this->twoFactor;

        if ($organization->isDirty()) {
            $changed = $organization->changedFields();
            $organization->save();
            Audit::record('organization.settings_updated', $organization, metadata: ['changed' => $changed]);
        }

        Flux::toast(variant: 'success', text: __('admin.sign_in_providers.sign_in_methods_saved'));
    }

    /**
     * Whether password sign-in may be turned off, adding the reason to the
     * form when it may not.
     */
    protected function mayTurnPasswordsOff(Organization $organization): bool
    {
        $enabledProviders = $organization->oidcProviders()->where('enabled', true);

        if (! $enabledProviders->exists()) {
            $this->addError('passwordSignIn', __('admin.sign_in_providers.add_and_enable_a_sign'));

            return false;
        }

        if (! OidcIdentity::query()->where('user_id', auth()->id())->whereIn('oidc_provider_id', $enabledProviders->select('id'))->exists()) {
            $this->addError('passwordSignIn', __('admin.sign_in_providers.sign_in_with_a_provider_yourself'));

            return false;
        }

        $stranded = $this->peopleWithoutAWayIn(passwordSignIn: false);

        if ($stranded->isNotEmpty()) {
            $this->addError('passwordSignIn', $this->strandedMessage($stranded));

            return false;
        }

        return true;
    }

    /**
     * The organization's active people who would have no way to sign in with
     * these settings: those whose email none of its enabled providers, except
     * the one left out, accepts, and who can't use a password. A managed
     * account never can, and nobody can while password sign-in is off.
     *
     * @return Collection<int, User>
     */
    protected function peopleWithoutAWayIn(?OidcProvider $leavingOut = null, ?bool $passwordSignIn = null): Collection
    {
        $organization = Organization::current();
        $passwordSignIn ??= $organization->password_sign_in;

        $providers = $organization->oidcProviders()
            ->where('enabled', true)
            ->when($leavingOut, fn ($query) => $query->whereKeyNot($leavingOut->id))
            ->with('domains')
            ->get();

        return $organization->users()->wherePivotNull('deactivated_at')->orderBy('name')->get()
            ->filter(fn (User $user) => (! $passwordSignIn || $user->isManaged())
                && ! $providers->contains(fn (OidcProvider $provider) => $provider->acceptsEmail($user->email)))
            ->values()
            ->toBase();
    }

    /**
     * Why a change is refused: who it would leave with no way in, by name.
     *
     * @param  Collection<int, User>  $people
     */
    protected function strandedMessage(Collection $people): string
    {
        $names = $people->take(3)->pluck('name');

        if ($people->count() > 3) {
            $names->push(trans_choice('admin.sign_in_providers.count_others', $people->count() - 3, ['count' => $people->count() - 3]));
        }

        $names = $names->join(', ', $names->count() > 2 ? __('common.and_ending_a_list') : __('common.and'));

        return trans_choice('admin.sign_in_providers.this_would_leave_people_with', $people->count(), ['count' => $people->count(), 'names' => $names]);
    }

    #[Computed]
    public function canCreateAccounts(): bool
    {
        return $this->editingId !== null && $this->findProvider($this->editingId)->domains()->verified()->exists();
    }

    /**
     * Why "Create accounts for new people" can't be turned on yet.
     */
    #[Computed]
    public function createAccountsHint(): string
    {
        return match (true) {
            $this->editingId === null => __('admin.sign_in_providers.save_the_provider_then_add'),
            config('app.self_hosted') => __('admin.sign_in_providers.add_an_email_domain_from'),
            default => __('admin.sign_in_providers.add_and_verify_an_email'),
        };
    }

    #[Computed]
    public function domainsProvider(): ?OidcProvider
    {
        return $this->domainsProviderId
            ? Organization::current()->oidcProviders()->with(['domains' => fn ($query) => $query->orderBy('domain')])->find($this->domainsProviderId)
            : null;
    }

    public function create(): void
    {
        $this->authorize('org-admin');
        $this->resetExcept('passwordSignIn', 'twoFactor');
        $this->newProviderId = (new OidcProvider)->newUniqueId();
        $this->resetValidation();
        Flux::modal('provider-form')->show();
    }

    /**
     * Fill the provider form with a saved provider, to edit it.
     */
    protected function fillForm(OidcProvider $provider): void
    {
        $this->editingId = $provider->id;
        $this->name = $provider->name;
        $this->issuer = $provider->issuer;
        $this->clientId = $provider->client_id;
        $this->clientSecret = '';
        $this->scopes = $provider->scopes;
        $this->enabled = $provider->enabled;
        $this->allowRegistration = $provider->allow_registration;
        $this->trustEmail = $provider->trust_email;
        $this->resetValidation();
    }

    public function save(): void
    {
        $this->authorize('org-admin');

        $organization = Organization::current();

        $this->validate([
            'name' => ['required', 'string', 'max:100'],
            'issuer' => ['required', 'url:http,https', 'max:255', function (string $attribute, mixed $value, Closure $fail) {
                try {
                    OidcClient::assertSecureIssuer(rtrim((string) $value, '/'));
                } catch (RuntimeException $exception) {
                    $fail($exception->getMessage());
                }
            }],
            'clientId' => ['required', 'string', 'max:255'],
            'clientSecret' => [$this->editingId ? 'nullable' : 'required', 'string', 'max:2000'],
            'scopes' => ['required', 'string', 'max:255'],
        ]);

        if ($organization->oidcProviders()->where('name', $this->name)->when($this->editingId, fn ($query) => $query->whereKeyNot($this->editingId))->exists()) {
            $this->addError('name', __('admin.sign_in_providers.another_provider_already_uses_this'));

            return;
        }

        $alreadyCreatesAccounts = $this->editingId && $this->findProvider($this->editingId)->allow_registration;

        if ($this->allowRegistration && ! $alreadyCreatesAccounts && ! $this->canCreateAccounts()) {
            $this->addError('allowRegistration', $this->createAccountsHint());

            return;
        }

        $turningOff = $this->editingId && ! $this->enabled && $this->findProvider($this->editingId)->enabled;
        $stranded = $turningOff ? $this->peopleWithoutAWayIn(leavingOut: $this->findProvider($this->editingId)) : collect();

        if ($stranded->isNotEmpty()) {
            $this->addError('enabled', $this->strandedMessage($stranded));

            return;
        }

        $provider = $this->editingId
            ? $this->findProvider($this->editingId)
            : $organization->oidcProviders()->make()->forceFill(['id' => $this->newProviderId ??= (new OidcProvider)->newUniqueId()]);

        $provider->fill([
            'name' => $this->name,
            'issuer' => rtrim($this->issuer, '/'),
            'client_id' => $this->clientId,
            'scopes' => $this->scopes,
            'enabled' => $this->enabled,
            'allow_registration' => $this->allowRegistration,
            'trust_email' => $this->trustEmail,
        ]);

        if ($this->clientSecret !== '') {
            $provider->client_secret = $this->clientSecret;
        }

        $creating = ! $provider->exists;
        $changed = array_values(array_diff(array_keys($provider->getDirty()), ['client_secret']));
        $secretChanged = $provider->isDirty('client_secret');

        // People's IDs are only unique within one issuer, so links made
        // through the old one could match someone else at the new one. Each
        // person links again by email on their next sign-in.
        $linksCleared = DB::transaction(function () use ($provider, $creating) {
            $issuerChanged = ! $creating && $provider->isDirty('issuer');
            $provider->save();

            return $issuerChanged ? $provider->identities()->delete() : 0;
        });

        Audit::record($creating ? 'oidc_provider.created' : 'oidc_provider.updated', $provider, metadata: $creating ? [] : array_filter([
            'changed' => $changed,
            'client_secret' => $secretChanged ? 'replaced' : null,
            'links_cleared' => $linksCleared ?: null,
        ]));

        $this->providerSaved($provider, $creating);
    }

    public function test(string $id, OidcClient $client): void
    {
        $this->authorize('org-admin');

        $provider = $this->findProvider($id);

        try {
            $client->discover($provider);
            Flux::toast(variant: 'success', text: __('admin.sign_in_providers.name_answered_with_a_valid', ['name' => $provider->name]));
        } catch (RuntimeException $exception) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());
        }
    }

    public function delete(string $id): void
    {
        $this->authorize('org-admin');

        $provider = $this->findProvider($id);
        $stranded = $provider->enabled ? $this->peopleWithoutAWayIn(leavingOut: $provider) : collect();

        if ($stranded->isNotEmpty()) {
            Flux::toast(variant: 'danger', text: $this->strandedMessage($stranded));

            return;
        }

        $provider->delete();
        Audit::record('oidc_provider.deleted', $provider);

        $this->providerDeleted();
    }

    public function addDomain(): void
    {
        $this->authorize('org-admin');

        $organization = Organization::current();
        $provider = $this->findProvider((string) $this->domainsProviderId);
        $this->newDomain = OidcDomain::normalize($this->newDomain);

        $this->validate([
            'newDomain' => ['required', 'string', 'max:253', 'regex:/^(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/'],
        ], [
            'newDomain.required' => __('admin.sign_in_providers.enter_a_domain_such_as'),
            'newDomain.regex' => __('admin.sign_in_providers.enter_a_domain_such_as'),
        ]);

        $existing = $organization->oidcDomains()->with('provider')->where('domain', $this->newDomain)->first();

        if (! $existing && (new OidcDomain(['organization_id' => $organization->id, 'domain' => $this->newDomain]))->isVerifiedElsewhere()) {
            $this->addError('newDomain', __('admin.sign_in_providers.another_organization_has_verified', ['domain' => $this->newDomain]));

            return;
        }

        if ($existing) {
            $this->addError('newDomain', __('admin.sign_in_providers.domain_already_belongs_to_name', ['domain' => $existing->domain, 'name' => $existing->provider->name]));

            return;
        }

        // A provider with domains accepts only emails on them, so a new
        // domain can leave people out. It's added, checked, and taken back
        // if it would leave anyone new with no way in.
        $strandedBefore = $this->peopleWithoutAWayIn();

        DB::beginTransaction();
        $domain = $provider->domains()->create(['organization_id' => $organization->id, 'domain' => $this->newDomain]);
        $newlyStranded = $this->peopleWithoutAWayIn()->whereNotIn('id', $strandedBefore->pluck('id'));

        if ($newlyStranded->isNotEmpty()) {
            DB::rollBack();
            $this->addError('newDomain', $this->strandedMessage($newlyStranded->values()));

            return;
        }

        DB::commit();
        Audit::record('oidc_provider.domain_added', $domain, metadata: ['provider' => $provider->name], label: $domain->domain);

        $this->reset('addingDomain', 'newDomain');
    }

    /**
     * Show or hide a pending domain's verification steps.
     */
    public function toggleVerification(string $id): void
    {
        $this->authorize('org-admin');

        $domain = Organization::current()->oidcDomains()->findOrFail($id);
        $this->verifyingDomainId = $this->verifyingDomainId === $domain->id ? null : $domain->id;
        $this->resetValidation('verify');
    }

    /**
     * Look up the domain's TXT record and mark it verified when it holds the
     * expected value.
     */
    public function checkDomain(string $id, DnsTxtLookup $dns): void
    {
        $this->authorize('org-admin');

        $domain = Organization::current()->oidcDomains()->with('provider')->findOrFail($id);
        $this->resetValidation('verify');

        if ($domain->isVerified()) {
            return;
        }

        if ($domain->isVerifiedElsewhere()) {
            $this->addError('verify', __('admin.sign_in_providers.another_organization_has_verified', ['domain' => $domain->domain]));

            return;
        }

        if (! in_array($domain->txtRecordValue(), $dns->records($domain->txtRecordName()) ?? [], true)) {
            $this->addError('verify', __('admin.sign_in_providers.not_found_yet_dns_changes'));

            return;
        }

        $domain->update(['verified_at' => now()]);
        Audit::record('oidc_provider.domain_verified', $domain, metadata: ['provider' => $domain->provider->name], label: $domain->domain);

        $this->verifyingDomainId = null;
        Flux::toast(variant: 'success', text: __('admin.sign_in_providers.domain_verified', ['domain' => $domain->domain]));
    }

    public function deleteDomain(string $id): void
    {
        $this->authorize('org-admin');

        $domain = Organization::current()->oidcDomains()->with('provider')->findOrFail($id);
        $domain->delete();
        Audit::record('oidc_provider.domain_deleted', $domain, metadata: ['provider' => $domain->provider->name], label: $domain->domain);

        $provider = $domain->provider;

        if ($provider->allow_registration && ! $provider->domains()->exists()) {
            $provider->update(['allow_registration' => false]);
            Audit::record('oidc_provider.updated', $provider, metadata: ['changed' => ['allow_registration']]);
            Flux::toast(text: __('admin.sign_in_providers.name_no_longer_creates_accounts', ['name' => $provider->name]));
        }
    }

    /**
     * The redirect URI to register with the provider, which carries its ID.
     */
    public function callbackUrl(): string
    {
        return route('oidc.callback', $this->editingId ?? ($this->newProviderId ??= (new OidcProvider)->newUniqueId()));
    }

    protected function findProvider(string $id): OidcProvider
    {
        return Organization::current()->oidcProviders()->findOrFail($id);
    }
}
