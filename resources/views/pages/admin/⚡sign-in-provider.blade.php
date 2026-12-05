<?php

use App\Livewire\SignInProviderPage;
use App\Models\OidcProvider;
use App\Models\Organization;
use App\Support\Audit;
use Flux\Flux;
use Livewire\Attributes\Computed;

/**
 * One sign-in provider's page, under Org settings › Sign-in options: its
 * settings (edited in a dialog), its email domains, and its delegated
 * access, one section under another. The switch beside its name turns it
 * on or off.
 */
new class extends SignInProviderPage {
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
        Flux::modal('provider-form')->close();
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
    <x-pages::admin.layout :heading="$this->provider->name">
        <x-slot:back>
            <flux:link variant="subtle" :href="route('admin.sign-in-providers')" wire:navigate>← {{ __('admin.sign_in_providers.return_to_sign_in') }}</flux:link>
        </x-slot:back>

        <x-slot:badge>
            @if ($this->provider->enabled)
                <flux:badge size="sm" color="green">{{ __('admin.sign_in_providers.enabled') }}</flux:badge>
            @else
                <flux:badge size="sm">{{ __('admin.sign_in_providers.disabled') }}</flux:badge>
            @endif
        </x-slot:badge>

        <x-slot:details>
            <div class="font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $this->provider->issuer }}</div>
        </x-slot:details>

        <x-slot:actions>
            <flux:button size="sm" variant="ghost" icon="signal" wire:click="test('{{ $this->provider->id }}')" :tooltip="__('admin.sign_in_providers.check_discovery')" :aria-label="__('admin.sign_in_providers.check_discovery_help', ['name' => $this->provider->name])" data-test="check-discovery" />
            @php
                $turnOn = \Illuminate\Support\Js::from([
                    'title' => __('admin.sign_in_providers.turn_on_name', ['name' => $this->provider->name]),
                    'message' => __('admin.sign_in_providers.turn_on_name_message', ['name' => $this->provider->name]),
                    'confirm' => __('admin.sign_in_providers.turn_on'),
                ]);
                $turnOff = \Illuminate\Support\Js::from([
                    'title' => __('admin.sign_in_providers.turn_off_name', ['name' => $this->provider->name]),
                    'message' => __('admin.sign_in_providers.turn_off_name_message', ['name' => $this->provider->name]),
                    'confirm' => __('admin.sign_in_providers.turn_off'),
                    'danger' => true,
                ]);
            @endphp
            {{-- The switch asks first; it sends nothing until the dialog is confirmed, and flips back if it is cancelled. --}}
            <flux:switch wire:model="enabled"
                x-on:change="const on = $event.target.checked; $confirm(on ? {{ $turnOn }} : {{ $turnOff }}).then((ok) => ok ? $wire.$set('enabled', on) : ($wire.enabled = ! on))"
                :aria-label="__('admin.sign_in_providers.name_sign_in', ['name' => $this->provider->name])" data-test="provider-enabled" />
        </x-slot:actions>

        <div class="space-y-4">
            <section class="rounded-lg border border-zinc-200 p-5 dark:border-zinc-700" data-test="provider-settings">
                <div class="flex flex-wrap items-center justify-between gap-4">
                    <flux:heading>{{ __('admin.sign_in_providers.settings') }}</flux:heading>
                    <flux:modal.trigger name="provider-form">
                        <flux:button size="sm" icon="pencil-square" class="-my-1.5" data-test="edit-provider">{{ __('common.edit') }}</flux:button>
                    </flux:modal.trigger>
                </div>
                <dl class="mt-4 grid grid-cols-1 gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('admin.sign_in_providers.client_id') }}</dt>
                        <dd class="mt-1 font-mono text-xs break-all">{{ $this->provider->client_id }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('admin.sign_in_providers.scopes') }}</dt>
                        <dd class="mt-1 font-mono text-xs break-all">{{ $this->provider->scopes }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('admin.sign_in_providers.new_people') }}</dt>
                        <dd class="mt-1">{{ $this->provider->createsAccounts() ? __('admin.sign_in_providers.get_an_account') : __('admin.sign_in_providers.need_an_invitation') }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('admin.sign_in_providers.trusts_email_addresses') }}</dt>
                        <dd class="mt-1">{{ $this->provider->trust_email ? __('common.yes') : __('common.no') }}</dd>
                    </div>
                    <div class="sm:col-span-2 lg:col-span-4">
                        <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('admin.sign_in_providers.redirect_uri') }}</dt>
                        <dd class="mt-1 font-mono text-xs break-all">{{ route('oidc.callback', $this->provider) }}</dd>
                    </div>
                </dl>
            </section>

            <section id="email-domains" class="rounded-lg border border-zinc-200 p-5 dark:border-zinc-700" data-test="provider-domains">
                <flux:heading class="mb-2">{{ __('admin.sign_in_providers.email_domains') }}</flux:heading>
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
                                    @php
                                        $remove = '$wire.deleteDomain('.\Illuminate\Support\Js::from($domain->id).')';
                                        $removeDomain = $domain->isVerified()
                                            ? '$confirm('.\Illuminate\Support\Js::from([
                                                'title' => __('admin.sign_in_providers.remove_verified_domain'),
                                                'message' => __(config('app.self_hosted') ? 'admin.sign_in_providers.remove_domain_name_from_provider' : 'admin.sign_in_providers.remove_domain_name_from_provider_hosted', ['domain' => $domain->domain, 'provider' => $this->domainsProvider->name]),
                                                'confirm' => __('admin.sign_in_providers.remove'),
                                                'danger' => true,
                                            ]).').then((ok) => ok && '.$remove.')'
                                            : $remove;
                                    @endphp
                                    <flux:button size="sm" variant="ghost" icon="trash" x-on:click="{{ $removeDomain }}" :aria-label="__('admin.sign_in_providers.remove_domain', ['domain' => $domain->domain])" />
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
            </section>

            <section id="delegated-access" class="rounded-lg border border-zinc-200 p-5 dark:border-zinc-700" data-test="provider-delegated-access">
                <flux:heading class="mb-2">{{ __('delegated_access.title') }}</flux:heading>
                <livewire:pages::admin.delegated-access :provider="$this->provider" :key="'delegated-access-'.$this->provider->id" />
            </section>

            <section class="flex flex-wrap items-center justify-between gap-4 rounded-lg border border-zinc-200 p-5 dark:border-zinc-700">
                <div>
                    <flux:heading>{{ __('admin.sign_in_providers.delete_provider') }}</flux:heading>
                    <flux:text size="sm" class="mt-1">{{ __('admin.sign_in_providers.delete_name_people_who_signed', ['name' => $this->provider->name]) }}</flux:text>
                </div>
                <flux:button size="sm" variant="danger" x-on:click="$confirm({{ \Illuminate\Support\Js::from(['title' => __('admin.sign_in_providers.delete_sign_in_provider'), 'message' => __('admin.sign_in_providers.delete_name_people_who_signed', ['name' => $this->provider->name]), 'confirm' => __('common.delete'), 'danger' => true]) }}).then((ok) => ok && $wire.delete('{{ $this->provider->id }}'))" data-test="delete-provider">{{ __('common.delete') }}</flux:button>
            </section>
        </div>

        <flux:modal name="provider-form" class="md:w-xl">
            <form wire:submit="save" class="space-y-6">
                <flux:heading size="lg">{{ __('admin.sign_in_providers.edit_sign_in_provider') }}</flux:heading>

                @include('partials.sign-in-provider-fields', ['withEnabled' => false])

                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">{{ __('common.cancel') }}</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary" data-test="save-provider">{{ __('common.save') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    </x-pages::admin.layout>
</section>
