<?php

use App\Livewire\SignInProviderPage;
use App\Models\OidcProvider;
use App\Models\Organization;
use App\Support\Audit;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * One sign-in provider's page, under Org settings › Sign-in options: its
 * settings, its email domains, and its delegated access, each on a tab.
 * The switch beside its name turns it on or off.
 */
new class extends SignInProviderPage {
    #[Url]
    public string $tab = 'settings';

    public function mount(OidcProvider $provider): void
    {
        $this->authorize('org-admin');
        abort_unless($provider->organization_id === Organization::current()?->id, 404);

        $this->fillForm($provider);
        $this->domainsProviderId = $provider->id;
        $this->passwordSignIn = Organization::current()->password_sign_in;
    }

    #[Computed]
    public function provider(): OidcProvider
    {
        return $this->findProvider((string) $this->editingId);
    }

    /**
     * The switch beside the provider's name turns it on or off at once.
     * Turning it off is refused while it is the only way in for someone in
     * the organization.
     */
    public function updatedEnabled(bool $value): void
    {
        $this->authorize('org-admin');

        $provider = $this->provider;

        if ($value === $provider->enabled) {
            return;
        }

        $stranded = $value ? collect() : $this->peopleWithoutAWayIn(leavingOut: $provider);

        if ($stranded->isNotEmpty()) {
            $this->enabled = true;
            $this->addError('enabled', $this->strandedMessage($stranded));
            Flux::toast(variant: 'danger', text: $this->strandedMessage($stranded));

            return;
        }

        $provider->update(['enabled' => $value]);
        Audit::record('oidc_provider.updated', $provider, metadata: ['changed' => ['enabled']]);
        unset($this->provider);

        Flux::toast(text: $value
            ? __('admin.sign_in_providers.name_is_enabled', ['name' => $provider->name])
            : __('admin.sign_in_providers.name_is_off', ['name' => $provider->name]));
    }

    protected function providerSaved(OidcProvider $provider, bool $creating): void
    {
        Flux::toast(variant: 'success', text: __('admin.sign_in_providers.sign_in_provider_saved'));
        $this->fillForm($provider->refresh());
        unset($this->provider);
    }

    protected function providerDeleted(): void
    {
        $this->redirectRoute('admin.sign-in-providers', navigate: true);
    }

    public function render()
    {
        return $this->view()->title($this->provider->name);
    }
}; ?>

<section class="w-full">
    <x-pages::admin.layout :heading="$this->provider->name" :subheading="$this->provider->issuer">
        <x-slot:back>
            <flux:link variant="subtle" :href="route('admin.sign-in-providers')" wire:navigate>← {{ __('admin.sign_in_providers.return_to_sign_in') }}</flux:link>
        </x-slot:back>

        <x-slot:actions>
            @if ($this->provider->enabled)
                <flux:badge size="sm" color="green">{{ __('admin.sign_in_providers.enabled') }}</flux:badge>
            @else
                <flux:badge size="sm">{{ __('admin.sign_in_providers.off') }}</flux:badge>
            @endif
            <flux:button size="sm" wire:click="test('{{ $this->provider->id }}')" data-test="check-discovery">{{ __('admin.sign_in_providers.check_discovery') }}</flux:button>
            <flux:switch wire:model.live="enabled" :aria-label="__('admin.sign_in_providers.name_sign_in', ['name' => $this->provider->name])" data-test="provider-enabled" />
        </x-slot:actions>

        <x-tabs :tabs="['settings' => __('admin.sign_in_providers.settings'), 'domains' => __('admin.sign_in_providers.email_domains'), 'delegated-access' => __('delegated_access.title')]" :selected="$tab" wire:model="tab" :label="$this->provider->name">
            <x-tabs.panel name="settings">
                <form wire:submit="save" class="max-w-2xl space-y-6">
                    @include('partials.sign-in-provider-fields', ['withEnabled' => false])

                    <div class="flex justify-end">
                        <flux:button type="submit" variant="primary" data-test="save-provider">{{ __('common.save') }}</flux:button>
                    </div>
                </form>

                <div class="mt-10 flex max-w-2xl flex-wrap items-center justify-between gap-4 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                    <div>
                        <flux:heading>{{ __('admin.sign_in_providers.delete_sign_in_provider') }}</flux:heading>
                        <flux:text size="sm" class="mt-1">{{ __('admin.sign_in_providers.delete_name_people_who_signed', ['name' => $this->provider->name]) }}</flux:text>
                    </div>
                    <flux:button size="sm" variant="danger" x-on:click="$confirm({{ \Illuminate\Support\Js::from(['title' => __('admin.sign_in_providers.delete_sign_in_provider'), 'message' => __('admin.sign_in_providers.delete_name_people_who_signed', ['name' => $this->provider->name]), 'confirm' => __('common.delete'), 'danger' => true]) }}).then((ok) => ok && $wire.delete('{{ $this->provider->id }}'))" data-test="delete-provider">{{ __('common.delete') }}</flux:button>
                </div>
            </x-tabs.panel>

            <x-tabs.panel name="domains">
                @if ($this->domainsProvider)
                <div class="space-y-6">
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <flux:text class="max-w-2xl">{{ __('admin.sign_in_providers.name_accepts_only_email_addresses', ['name' => $this->domainsProvider->name]) }}</flux:text>
                        @unless ($addingDomain)
                            <flux:button size="sm" icon="plus" wire:click="$set('addingDomain', true)" data-test="add-domain">{{ __('admin.sign_in_providers.add_domain') }}</flux:button>
                        @endunless
                    </div>

                    @if ($addingDomain)
                        <form wire:submit="addDomain" class="flex items-start gap-2" x-init="$nextTick(() => $el.querySelector('input')?.focus())">
                            <div class="flex-1">
                                <flux:input wire:model="newDomain" placeholder="acme.com" :aria-label="__('admin.sign_in_providers.domain')" />
                                <flux:error name="newDomain" />
                            </div>
                            <flux:button wire:click="$set('addingDomain', false)" variant="ghost">{{ __('common.cancel') }}</flux:button>
                            <flux:button type="submit" variant="primary" data-test="save-domain">{{ __('admin.sign_in_providers.add_domain') }}</flux:button>
                        </form>
                    @endif

                    @unless (config('app.self_hosted'))
                        <flux:text>{{ __('admin.sign_in_providers.pending_domains_already_turn_away') }}</flux:text>
                    @endunless

                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ __('admin.sign_in_providers.domain') }}</flux:table.column>
                            @unless (config('app.self_hosted'))
                                <flux:table.column>{{ __('common.status') }}</flux:table.column>
                            @endunless
                            <flux:table.column></flux:table.column>
                        </flux:table.columns>
                        <flux:table.rows>
                            @forelse ($this->domainsProvider->domains as $domain)
                                <flux:table.row :key="$domain->id">
                                    <flux:table.cell>{{ $domain->domain }}</flux:table.cell>
                                    @unless (config('app.self_hosted'))
                                        <flux:table.cell>
                                            @if ($domain->isVerified() && $domain->record_missing_since)
                                                <flux:badge size="sm" color="amber" icon="exclamation-triangle" data-test="record-missing-{{ $domain->domain }}">{{ __('admin.sign_in_providers.record_missing_since_date', ['date' => $domain->record_missing_since->toFormattedDateString()]) }}</flux:badge>
                                                <flux:text size="sm" class="mt-1">{{ __('admin.sign_in_providers.verification_is_removed_on', ['date' => $domain->verificationRemovedOn()->toFormattedDateString()]) }}</flux:text>
                                            @elseif ($domain->isVerified())
                                                <flux:badge size="sm" color="green">{{ __('admin.sign_in_providers.verified') }}</flux:badge>
                                            @else
                                                <flux:badge size="sm" color="amber">{{ __('admin.sign_in_providers.pending_verification') }}</flux:badge>
                                            @endif
                                        </flux:table.cell>
                                    @endunless
                                    <flux:table.cell align="end">
                                        @unless ($domain->isVerified())
                                            <flux:button size="sm" wire:click="toggleVerification('{{ $domain->id }}')" data-test="verify-{{ $domain->domain }}">
                                                {{ $verifyingDomainId === $domain->id ? __('admin.sign_in_providers.hide') : __('admin.sign_in_providers.verify') }}
                                            </flux:button>
                                        @endunless
                                        <flux:button size="sm" variant="ghost" icon="trash" wire:click="deleteDomain('{{ $domain->id }}')" :aria-label="__('admin.sign_in_providers.remove_domain', ['domain' => $domain->domain])" />
                                    </flux:table.cell>
                                </flux:table.row>
                            @empty
                                <flux:table.row>
                                    <flux:table.cell colspan="3" class="text-center text-zinc-500">{{ __('admin.sign_in_providers.no_domains_name_accepts_any', ['name' => $this->domainsProvider->name]) }}</flux:table.cell>
                                </flux:table.row>
                            @endforelse
                        </flux:table.rows>
                    </flux:table>

                    @if ($verifying = $this->domainsProvider->domains->firstWhere('id', $verifyingDomainId))
                        <div class="space-y-3 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                            <flux:heading>{{ __('admin.sign_in_providers.verify_domain', ['domain' => $verifying->domain]) }}</flux:heading>
                            <flux:text>{{ __('admin.sign_in_providers.add_this_txt_record_at', ['domain' => $verifying->domain]) }}</flux:text>
                            <flux:input :label="__('common.name')" :value="$verifying->txtRecordName()" readonly copyable />
                            <flux:input :label="__('common.value')" :value="$verifying->txtRecordValue()" readonly copyable />
                            <div class="flex flex-wrap items-center gap-3">
                                <flux:button size="sm" variant="primary" wire:click="checkDomain('{{ $verifying->id }}')" data-test="check-domain">{{ __('admin.sign_in_providers.check_now') }}</flux:button>
                                <flux:error name="verify" />
                            </div>
                        </div>
                    @endif

                </div>
                @endif
            </x-tabs.panel>

            <x-tabs.panel name="delegated-access">
                <livewire:pages::admin.delegated-access :provider="$this->provider" :key="'delegated-access-'.$this->provider->id" />
            </x-tabs.panel>
        </x-tabs>
    </x-pages::admin.layout>
</section>
