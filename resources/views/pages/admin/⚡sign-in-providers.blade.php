<?php

use App\Enums\TwoFactorPolicy;
use App\Livewire\SignInProviderPage;
use App\Models\OidcProvider;
use App\Models\Organization;
use Flux\Flux;
use Livewire\Attributes\Computed;

/**
 * Org settings › Sign-in options: email and password sign-in with its
 * two-factor policy, and a card for each sign-in provider. A provider's
 * settings, email domains, and delegated access are on its own page.
 */
new class extends SignInProviderPage {
    public function mount(): void
    {
        $this->fillPasswordSettings();
    }

    /**
     * Open the email and password modal with the saved settings, so a change
     * cancelled earlier doesn't come back.
     */
    public function editPasswordSettings(): void
    {
        $this->authorize('org-admin');
        $this->fillPasswordSettings();
        $this->resetErrorBag();
        Flux::modal('password-settings')->show();
    }

    public function saveSignInMethods(): void
    {
        $this->resetErrorBag();
        parent::saveSignInMethods();

        if ($this->getErrorBag()->isEmpty()) {
            Flux::modal('password-settings')->close();
        }
    }

    private function fillPasswordSettings(): void
    {
        $this->passwordSignIn = Organization::current()->password_sign_in;
        $this->twoFactor = Organization::current()->twoFactorPolicy()->value;
    }

    #[Computed]
    public function providers()
    {
        return Organization::current()->oidcProviders()
            ->withCount([
                'identities',
                'identities as ready_count' => fn ($query) => $query->whereNotNull('refresh_token'),
                'delegatedAccesses',
            ])
            ->with(['domains' => fn ($query) => $query->orderBy('domain')])
            ->orderBy('name')
            ->get();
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
     * A new provider opens on its own page, where its email domains and
     * delegated access are set up next.
     */
    protected function providerSaved(OidcProvider $provider, bool $creating): void
    {
        Flux::modal('provider-form')->close();
        Flux::toast(variant: 'success', text: __('admin.sign_in_providers.sign_in_provider_saved'));
        $this->resetExcept('passwordSignIn', 'twoFactor');

        if ($creating) {
            $this->redirectRoute('admin.sign-in-provider', $provider, navigate: true);
        }
    }

    protected function providerDeleted(): void
    {
        Flux::toast(text: __('admin.sign_in_providers.sign_in_provider_deleted'));
    }

    public function render()
    {
        return $this->view()->title(__('admin.sign_in_providers.title'));
    }
}; ?>

<section class="w-full">
    <x-pages::admin.layout :heading="__('admin.sign_in_providers.built_in_auth')" :subheading="__('admin.sign_in_providers.how_people_sign_in')">
        @php($organization = \App\Models\Organization::current())
        <section class="rounded-lg border border-zinc-200 dark:border-zinc-700" data-test="password-card">
            <div class="flex flex-wrap items-start justify-between gap-4 px-5 pt-5 pb-4">
                <div class="min-w-0 flex-1">
                    <div class="flex items-center gap-2">
                        <flux:heading>{{ __('admin.sign_in_providers.email_and_password') }}</flux:heading>
                        @if ($organization->password_sign_in)
                            <flux:badge size="sm" color="green">{{ __('admin.sign_in_providers.enabled') }}</flux:badge>
                        @else
                            <flux:badge size="sm">{{ __('admin.sign_in_providers.disabled') }}</flux:badge>
                        @endif
                    </div>
                    <flux:text class="mt-2 max-w-3xl">{{ __('admin.sign_in_providers.people_sign_in_with_their') }}</flux:text>
                </div>
                <flux:button size="sm" class="-my-1.5" wire:click="editPasswordSettings" data-test="edit-password-settings">{{ __('admin.sign_in_providers.manage') }}</flux:button>
            </div>

            @if ($organization->password_sign_in)
                <dl class="grid grid-cols-2 gap-3 border-t border-zinc-100 px-5 pt-4 pb-5 text-sm md:grid-cols-4 dark:border-zinc-800">
                    <div>
                        <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('common.two_factor_authentication') }}</dt>
                        <dd data-test="two-factor-summary">{{ $organization->twoFactorPolicy()->label() }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('admin.sign_in_providers.set_up_two_factor') }}</dt>
                        <dd>{{ trans_choice('admin.sign_in_providers.count_users', $this->peopleWithTwoFactor, ['count' => $this->peopleWithTwoFactor]) }}</dd>
                    </div>
                </dl>
            @endif
        </section>

        <div class="mt-10 mb-4 flex flex-wrap items-end justify-between gap-4">
            <div>
                <flux:heading size="lg" level="2">{{ __('common.sign_in_providers') }}</flux:heading>
                <flux:text class="mt-1">{{ __('admin.sign_in_providers.let_people_sign_in_with') }}</flux:text>
            </div>
            <flux:button icon="plus" wire:click="create" data-test="add-provider">{{ __('admin.sign_in_providers.add_provider') }}</flux:button>
        </div>

        <div class="space-y-3">
            @forelse ($this->providers as $provider)
                <div wire:key="provider-{{ $provider->id }}" class="rounded-lg border border-zinc-200 dark:border-zinc-700" data-test="provider-{{ str($provider->name)->slug() }}">
                    <div class="flex flex-wrap items-center justify-between gap-3 px-5 pt-5 pb-4">
                        <div class="min-w-0">
                            <div class="flex items-center gap-2">
                                <span class="font-medium">{{ $provider->name }}</span>
                                @if ($provider->enabled)
                                    <flux:badge size="sm" color="green">{{ __('admin.sign_in_providers.enabled') }}</flux:badge>
                                @else
                                    <flux:badge size="sm">{{ __('admin.sign_in_providers.disabled') }}</flux:badge>
                                @endif
                            </div>
                            <div class="mt-1 truncate font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $provider->issuer }}</div>
                        </div>
                        <flux:button size="sm" :href="route('admin.sign-in-provider', $provider)" wire:navigate data-test="manage-{{ str($provider->name)->slug() }}">{{ __('admin.sign_in_providers.manage') }}</flux:button>
                    </div>

                    <dl class="grid grid-cols-2 gap-3 border-t border-zinc-100 px-5 pt-4 pb-5 text-sm md:grid-cols-4 dark:border-zinc-800">
                        <div>
                            <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('admin.sign_in_providers.email_domains') }}</dt>
                            <dd>
                                @if ($provider->domains->isEmpty())
                                    <span class="text-zinc-500 dark:text-zinc-400">{{ __('admin.sign_in_providers.any') }}</span>
                                @else
                                    {{ $provider->domains->first()->domain }}
                                    @if ($provider->domains->count() > 1)
                                        <span class="text-zinc-500 dark:text-zinc-400">{{ __('admin.sign_in_providers.plus_count', ['count' => $provider->domains->count() - 1]) }}</span>
                                    @endif
                                @endif
                                @if ($provider->domains->contains(fn ($domain) => ! $domain->isVerified()))
                                    <span class="ms-1 inline-block size-2 rounded-full bg-amber-500 align-middle" title="{{ __('admin.sign_in_providers.a_domain_is_waiting_on') }}" aria-label="{{ __('admin.sign_in_providers.a_domain_is_waiting_on') }}" data-test="pending-domains"></span>
                                @endif
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('admin.sign_in_providers.new_people') }}</dt>
                            <dd>{{ $provider->createsAccounts() ? __('admin.sign_in_providers.get_an_account') : __('admin.sign_in_providers.need_an_invitation') }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('admin.sign_in_providers.linked_users') }}</dt>
                            <dd>{{ $provider->identities_count }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('delegated_access.title') }}</dt>
                            <dd>
                                @if ($provider->delegated_accesses_count === 0)
                                    <span class="text-zinc-500 dark:text-zinc-400">{{ __('admin.sign_in_providers.none') }}</span>
                                @else
                                    {{ trans_choice('admin.sign_in_providers.count_services', $provider->delegated_accesses_count, ['count' => $provider->delegated_accesses_count]) }}
                                    <span class="{{ $provider->ready_count < $provider->identities_count ? 'text-amber-700 dark:text-amber-300' : 'text-zinc-500 dark:text-zinc-400' }}">· {{ __('admin.sign_in_providers.ready_of_total', ['ready' => $provider->ready_count, 'total' => $provider->identities_count]) }}</span>
                                @endif
                            </dd>
                        </div>
                    </dl>
                </div>
            @empty
                <div class="rounded-lg border border-dashed border-zinc-300 p-6 text-center text-sm text-zinc-500 dark:border-zinc-600 dark:text-zinc-400">{{ __('admin.sign_in_providers.no_sign_in_providers_yet') }}</div>
            @endforelse
        </div>

        <flux:modal name="password-settings" class="md:w-xl">
            <form wire:submit="saveSignInMethods" class="space-y-6">
                <flux:heading size="lg">{{ __('admin.sign_in_providers.email_and_password') }}</flux:heading>

                <flux:switch wire:model="passwordSignIn" :label="__('admin.sign_in_providers.password_sign_in')"
                    :description="__('admin.sign_in_providers.people_sign_in_with_their')" data-test="password-sign-in" />

                <div x-show="$wire.passwordSignIn" x-cloak class="space-y-3 border-t border-zinc-100 pt-6 dark:border-zinc-800">
                    <div>
                        <flux:heading>{{ __('common.two_factor_authentication') }}</flux:heading>
                        <flux:text size="sm" class="mt-1">{{ __('admin.sign_in_providers.for_password_sign_ins_ignored') }}</flux:text>
                    </div>
                    <flux:radio.group wire:model.live="twoFactor" variant="segmented" :aria-label="__('common.two_factor_authentication')" data-test="two-factor-policy">
                        @foreach (TwoFactorPolicy::cases() as $policy)
                            <flux:radio :value="$policy->value">{{ $policy->label() }}</flux:radio>
                        @endforeach
                    </flux:radio.group>
                    @if ($twoFactor === TwoFactorPolicy::Required->value)
                        <flux:text size="sm">{{ __('admin.sign_in_providers.people_without_it_set_it') }}</flux:text>
                    @elseif ($twoFactor === TwoFactorPolicy::Disabled->value && $this->peopleWithTwoFactor > 0)
                        <flux:text size="sm">{{ trans_choice('admin.sign_in_providers.count_people_have_it_set', $this->peopleWithTwoFactor, ['count' => $this->peopleWithTwoFactor]) }}</flux:text>
                    @endif
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">{{ __('common.cancel') }}</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary" data-test="save-sign-in-methods">{{ __('common.save') }}</flux:button>
                </div>
            </form>
        </flux:modal>

        <flux:modal name="provider-form" class="md:w-xl">
            <form wire:submit="save" class="space-y-6">
                <flux:heading size="lg">{{ __('admin.sign_in_providers.add_sign_in_provider') }}</flux:heading>

                @include('partials.sign-in-provider-fields')

                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">{{ __('common.cancel') }}</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary" data-test="save-provider">{{ __('admin.sign_in_providers.add_provider') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    </x-pages::admin.layout>
</section>
