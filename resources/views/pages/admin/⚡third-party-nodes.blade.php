<?php

use App\Credentials\CredentialType;
use App\Engine\NodePackage;
use App\Engine\NodePackages;
use App\Engine\NodeRegistry;
use App\Models\Organization;
use App\Support\Audit;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    /**
     * The packages to list, approved ones first, each with what it adds
     * and how many of the organization's workflows use it.
     *
     * @return array{approved: list<array<string, mixed>>, manual: list<array<string, mixed>>}
     */
    #[Computed]
    public function packages(): array
    {
        $packages = app(NodePackages::class);
        $registry = app(NodeRegistry::class);
        $organization = Organization::current();

        $describe = fn (NodePackage $package) => [
            'name' => $package->name(),
            'label' => $package->label(),
            'description' => $package->description(),
            'version' => $packages->version($package->name()),
            'adds' => [
                ...array_map(fn (string $class) => $registry->make($class::type())->label(), $package->nodes()),
                ...array_map(fn (CredentialType $type) => $type->label(), $package->credentialTypes()),
            ],
            'workflows' => $packages->workflowsUsing($package->name(), $organization)->count(),
            'enabled' => $packages->isEnabledFor($package->name(), $organization),
        ];

        return [
            'approved' => array_values(array_map($describe, $packages->approved())),
            'manual' => array_values(array_map($describe, $packages->manuallyInstalled())),
        ];
    }

    public function turnOn(string $name): void
    {
        $this->setEnabled($name, true);
    }

    public function turnOff(string $name): void
    {
        $this->setEnabled($name, false);
    }

    /**
     * Only approved packages have a switch: a manually installed one is
     * always on.
     */
    protected function setEnabled(string $name, bool $enabled): void
    {
        $this->authorize('org-admin');

        $packages = app(NodePackages::class);
        abort_unless(isset($packages->approved()[$name]), 404);

        $organization = Organization::current();
        $others = array_values(array_diff($organization->enabled_node_packages, [$name]));
        $organization->fill(['enabled_node_packages' => $enabled ? [...$others, $name] : $others]);

        if ($organization->isDirty()) {
            $organization->save();
            Audit::record($enabled ? 'organization.node_package_enabled' : 'organization.node_package_disabled', $organization, metadata: ['package' => $name], label: $name);
        }

        unset($this->packages);
        Flux::toast(variant: 'success', text: __($enabled ? 'admin.third_party_nodes.turned_on' : 'admin.third_party_nodes.turned_off', ['package' => $packages->all()[$name]->label()]));
    }

    public function render()
    {
        return $this->view()->title(__('admin.third_party_nodes.title'));
    }
}; ?>

<section class="w-full">
    <x-pages::admin.layout :heading="__('admin.third_party_nodes.title')" :subheading="__('admin.third_party_nodes.subheading')">
        <div class="space-y-10">
            @foreach (['approved', 'manual'] as $section)
                @continue($section === 'manual' && $this->packages['manual'] === [])

                <div class="space-y-3" data-test="{{ $section }}-packages">
                    <div>
                        <flux:heading size="sm">{{ __($section === 'approved' ? 'admin.third_party_nodes.approved' : 'admin.third_party_nodes.manually_installed') }}</flux:heading>
                        <flux:text class="text-xs">{{ __($section === 'approved' ? 'admin.third_party_nodes.approved_help' : 'admin.third_party_nodes.manually_installed_help') }}</flux:text>
                    </div>

                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ __('admin.third_party_nodes.package') }}</flux:table.column>
                            <flux:table.column>{{ __('admin.third_party_nodes.version') }}</flux:table.column>
                            <flux:table.column>{{ __('admin.third_party_nodes.adds') }}</flux:table.column>
                            <flux:table.column>{{ __('admin.third_party_nodes.used_by') }}</flux:table.column>
                            <flux:table.column></flux:table.column>
                        </flux:table.columns>
                        <flux:table.rows>
                            @forelse ($this->packages[$section] as $package)
                                <flux:table.row :key="$package['name']" data-test="package-{{ $package['name'] }}">
                                    <flux:table.cell>
                                        <div class="font-medium text-zinc-800 dark:text-white">{{ $package['label'] }}</div>
                                        <div class="font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $package['name'] }}</div>
                                        @if ($package['description'] !== '')
                                            <flux:text class="mt-1 max-w-md whitespace-normal text-xs">{{ $package['description'] }}</flux:text>
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell class="font-mono text-xs">{{ $package['version'] ?? '—' }}</flux:table.cell>
                                    <flux:table.cell>
                                        <div class="flex max-w-sm flex-wrap gap-1.5">
                                            @foreach ($package['adds'] as $added)
                                                <flux:badge size="sm">{{ $added }}</flux:badge>
                                            @endforeach
                                        </div>
                                    </flux:table.cell>
                                    <flux:table.cell>{{ trans_choice('admin.third_party_nodes.workflows_count', $package['workflows'], ['count' => $package['workflows']]) }}</flux:table.cell>
                                    <flux:table.cell align="end">
                                        @if ($section === 'manual')
                                            <flux:badge size="sm">{{ __('admin.third_party_nodes.always_on') }}</flux:badge>
                                        @elseif ($package['enabled'])
                                            <flux:badge size="sm" class="me-2">{{ __('admin.third_party_nodes.on') }}</flux:badge>
                                            @if ($package['workflows'] > 0)
                                                <flux:button size="sm" variant="ghost" data-test="turn-off"
                                                    x-on:click="$confirm({{ \Illuminate\Support\Js::from(['title' => __('admin.third_party_nodes.turn_off_title', ['package' => $package['label']]), 'message' => trans_choice('admin.third_party_nodes.turn_off_message', $package['workflows'], ['count' => $package['workflows']]), 'confirm' => __('admin.third_party_nodes.turn_off'), 'danger' => true]) }}).then((ok) => ok && $wire.turnOff({{ \Illuminate\Support\Js::from($package['name']) }}))">{{ __('admin.third_party_nodes.turn_off') }}</flux:button>
                                            @else
                                                <flux:button size="sm" variant="ghost" wire:click="turnOff({{ \Illuminate\Support\Js::from($package['name']) }})" data-test="turn-off">{{ __('admin.third_party_nodes.turn_off') }}</flux:button>
                                            @endif
                                        @else
                                            <flux:badge size="sm" class="me-2">{{ __('admin.third_party_nodes.off') }}</flux:badge>
                                            <flux:button size="sm" wire:click="turnOn({{ \Illuminate\Support\Js::from($package['name']) }})" data-test="turn-on">{{ __('admin.third_party_nodes.turn_on') }}</flux:button>
                                        @endif
                                    </flux:table.cell>
                                </flux:table.row>
                            @empty
                                <flux:table.row>
                                    <flux:table.cell colspan="5" class="text-center text-zinc-500">{{ __('admin.third_party_nodes.no_approved_packages') }}</flux:table.cell>
                                </flux:table.row>
                            @endforelse
                        </flux:table.rows>
                    </flux:table>
                </div>
            @endforeach
        </div>
    </x-pages::admin.layout>
</section>
