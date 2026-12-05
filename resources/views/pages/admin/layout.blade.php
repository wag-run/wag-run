@props(['heading', 'subheading' => null])

{{-- The page's own URL rather than the request's, because a Livewire action re-renders this layout from its update endpoint. --}}
@php
    $pageUrl = \Livewire\Livewire::originalUrl();
@endphp

<div>
    <x-page-heading :heading="__('navigation.org_settings')" :subheading="__('admin.layout.workspaces_users_sign_in_and')" />

    <div class="mb-8 border-b border-zinc-200 dark:border-zinc-700">
        <flux:navbar scrollable class="-mb-px [scrollbar-width:none]" :aria-label="__('navigation.org_settings')" data-test="org-settings-tabs">
            <flux:navbar.item :href="route('admin.workspaces')" :current="$pageUrl === route('admin.workspaces')" wire:navigate>{{ __('common.workspaces') }}</flux:navbar.item>
            <flux:navbar.item :href="route('admin.users')" :current="$pageUrl === route('admin.users')" wire:navigate>{{ __('common.users') }}</flux:navbar.item>
            <flux:navbar.item :href="route('admin.sign-in-providers')" :current="str_starts_with($pageUrl, route('admin.sign-in-providers'))" wire:navigate>{{ __('admin.sign_in_providers.title') }}</flux:navbar.item>
            <flux:navbar.item :href="route('admin.email')" :current="$pageUrl === route('admin.email')" wire:navigate>{{ __('admin.email.title') }}</flux:navbar.item>
            <flux:navbar.item :href="route('admin.available-nodes')" :current="$pageUrl === route('admin.available-nodes')" wire:navigate>{{ __('admin.available_nodes.title') }}</flux:navbar.item>
            <flux:navbar.item :href="route('admin.masking')" :current="$pageUrl === route('admin.masking')" wire:navigate>{{ __('admin.masking.title') }}</flux:navbar.item>
            <flux:navbar.item :href="route('admin.settings')" :current="$pageUrl === route('admin.settings')" wire:navigate>{{ __('admin.settings.title') }}</flux:navbar.item>

            <flux:spacer />

            <flux:navbar.item :href="route('admin.audit')" icon:trailing="arrow-up-right" :current="false" wire:navigate>{{ __('common.audit_log') }}</flux:navbar.item>
        </flux:navbar>
    </div>

    @isset($back)
        <div class="mb-2 text-sm">{{ $back }}</div>
    @endisset

    <div class="mb-6 flex flex-wrap items-start justify-between gap-4">
        <div>
            <div class="flex flex-wrap items-center gap-2">
                <flux:heading size="lg" level="2">{{ $heading }}</flux:heading>
                @isset($badge)
                    {{ $badge }}
                @endisset
            </div>
            @isset($details)
                <div class="mt-1">{{ $details }}</div>
            @elseif ($subheading)
                <flux:subheading>{{ $subheading }}</flux:subheading>
            @endisset
        </div>

        @isset($actions)
            <div class="flex items-center gap-2">{{ $actions }}</div>
        @endisset
    </div>

    {{ $slot }}
</div>
