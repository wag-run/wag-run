{{-- The sign-in provider form's fields, for the Add provider dialog and a provider's Settings tab. Pass withEnabled false where a switch elsewhere turns the provider on and off. --}}
<flux:input wire:model.live.debounce.300ms="name" :label="__('common.name')" :description="__('admin.sign_in_providers.shown_on_the_sign_in')" required />
<flux:input wire:model="issuer" :label="__('admin.sign_in_providers.issuer_url')" placeholder="https://id.example.com/realms/main" :description="__('admin.sign_in_providers.base_url_that_serves_well')" required />

<flux:field>
    <flux:label>{{ __('admin.sign_in_providers.redirect_uri') }}</flux:label>
    <flux:description>{{ __('admin.sign_in_providers.register_this_with_the_provider') }}</flux:description>
    <flux:input :value="$this->callbackUrl()" readonly copyable />
</flux:field>

<flux:input wire:model="clientId" :label="__('admin.sign_in_providers.client_id')" required />
<flux:input wire:model="clientSecret" type="password" :label="__('admin.sign_in_providers.client_secret')" viewable
    :placeholder="$editingId ? __('admin.sign_in_providers.leave_blank_to_keep_the') : ''" :required="! $editingId" />
<flux:input wire:model="scopes" :label="__('admin.sign_in_providers.scopes')" />

@if ($withEnabled ?? true)
    <flux:switch wire:model="enabled" :label="__('admin.sign_in_providers.show_on_the_sign_in')" />
@endif
<div>
    <flux:switch wire:model="allowRegistration" :label="__('admin.sign_in_providers.create_accounts_for_new_people')"
        :description="__('admin.sign_in_providers.also_called_just_in_time_jit')"
        :disabled="! $allowRegistration && ! $this->canCreateAccounts" data-test="allow-registration" />
    @unless ($allowRegistration || $this->canCreateAccounts || $errors->has('allowRegistration'))
        <flux:text size="sm" class="mt-2" data-test="allow-registration-hint">{{ $this->createAccountsHint }}</flux:text>
    @endunless
</div>
<flux:switch wire:model="trustEmail" :label="__('admin.sign_in_providers.trust_email_addresses_from_this')"
    :description="__('admin.sign_in_providers.link_sign_ins_to_existing')" />
