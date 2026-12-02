<?php

use App\Credentials\CredentialType;
use App\Engine\NodePackage;
use App\Engine\NodePackages;
use App\Engine\NodeRegistry;
use App\Models\Organization;
use App\Models\Workflow;
use App\Support\Audit;
use Flux\Flux;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component {
    use WithPagination;

    public const PER_PAGE = 15;

    /**
     * How many of a package's nodes and credential types the Adds column
     * names before the rest go behind "and N more".
     */
    public const ADDS_SHOWN = 5;

    #[Url]
    public string $search = '';

    /**
     * '' for both, 'enabled', or 'disabled'.
     */
    #[Url]
    public string $status = '';

    /**
     * '' for any, 'approved', 'manual', or 'development'.
     */
    #[Url]
    public string $source = '';

    #[Url]
    public string $sortBy = 'label';

    #[Url]
    public string $sortDirection = 'asc';

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'status', 'source'], true)) {
            $this->resetPage();
        }
    }

    public function sort(string $column): void
    {
        abort_unless(in_array($column, ['label', 'version', 'workflows'], true), 404);

        $this->sortDirection = $this->sortBy === $column && $this->sortDirection === 'asc' ? 'desc' : 'asc';
        $this->sortBy = $column;
        $this->resetPage();
    }

    /**
     * @return array<string, list<Workflow>>
     */
    #[Computed]
    public function workflowsByPackage(): array
    {
        return app(NodePackages::class)->workflowsUsing(Organization::current());
    }

    /**
     * Every package, with what it adds and how many of the organization's
     * workflows use it.
     *
     * @return list<array{name: string, composer: string, label: string, description: string, version: string|null, adds: list<string>, workflows: int, manual: bool, development: bool, enabled: bool}>
     */
    #[Computed]
    public function all(): array
    {
        $packages = app(NodePackages::class);
        $registry = app(NodeRegistry::class);
        $organization = Organization::current();
        $workflows = $this->workflowsByPackage;

        return array_values(array_map(fn (NodePackage $package) => [
            'name' => $package->name(),
            'composer' => $package->composerPackage(),
            'label' => $package->label(),
            'description' => $package->description(),
            'version' => $packages->version($package->name()),
            'adds' => [
                ...array_map(fn (string $class) => $registry->make($class::type())->label(), $package->nodes()),
                ...array_map(fn (CredentialType $type) => $type->label(), $package->credentialTypes()),
            ],
            'workflows' => count($workflows[$package->name()] ?? []),
            'manual' => ! $packages->isApproved($package->name()),
            'development' => $packages->isInDevelopment($package->name()),
            'enabled' => $packages->isEnabledFor($package->name(), $organization),
        ], $packages->all()));
    }

    /**
     * The page of packages to show: searched and filtered, with the ones
     * that are enabled first, then in the chosen order.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    #[Computed]
    public function packages(): LengthAwarePaginator
    {
        $search = mb_strtolower(trim($this->search));
        $direction = $this->sortDirection === 'desc' ? -1 : 1;
        $column = in_array($this->sortBy, ['label', 'version', 'workflows'], true) ? $this->sortBy : 'label';

        $rows = array_filter($this->all, fn (array $package) => ($search === '' || str_contains(mb_strtolower($package['label'].' '.$package['composer']), $search))
            && ($this->status === '' || $package['enabled'] === ($this->status === 'enabled'))
            && match ($this->source) {
                'approved' => ! $package['manual'],
                'manual' => $package['manual'] && ! $package['development'],
                'development' => $package['development'],
                default => true,
            });

        usort($rows, fn (array $a, array $b) => $b['enabled'] <=> $a['enabled']
            ?: $direction * ($column === 'workflows'
                ? $a['workflows'] <=> $b['workflows']
                : strnatcasecmp((string) $a[$column], (string) $b[$column]))
            ?: strnatcasecmp($a['label'], $b['label']));

        $page = $this->getPage();

        return new LengthAwarePaginator(array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE), count($rows), self::PER_PAGE, $page);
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
     * Only approved packages can be switched: a manually installed one is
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

        unset($this->all, $this->packages);
        Flux::toast(variant: 'success', text: __($enabled ? 'admin.third_party_nodes.package_enabled' : 'admin.third_party_nodes.package_disabled', ['package' => $packages->all()[$name]->label()]));
    }

    public function render()
    {
        return $this->view()->title(__('admin.third_party_nodes.title'));
    }
}; ?>

<section class="w-full">
    <x-pages::admin.layout :heading="__('admin.third_party_nodes.title')" :subheading="__('admin.third_party_nodes.subheading')">
        <div class="mb-4 flex flex-wrap items-center gap-2">
            <flux:input wire:model.live.debounce.300ms="search" size="sm" icon="magnifying-glass" clearable class="max-w-64"
                :placeholder="__('admin.third_party_nodes.search_packages')" :aria-label="__('admin.third_party_nodes.search_packages')" data-test="package-search" />
            <flux:select wire:model.live="status" size="sm" class="max-w-52" :aria-label="__('common.status')" data-test="status-filter">
                <flux:select.option value="">{{ __('admin.third_party_nodes.enabled_or_disabled') }}</flux:select.option>
                <flux:select.option value="enabled">{{ __('admin.third_party_nodes.enabled') }}</flux:select.option>
                <flux:select.option value="disabled">{{ __('admin.third_party_nodes.disabled') }}</flux:select.option>
            </flux:select>
            <flux:select wire:model.live="source" size="sm" class="max-w-52" :aria-label="__('admin.third_party_nodes.any_source')" data-test="source-filter">
                <flux:select.option value="">{{ __('admin.third_party_nodes.any_source') }}</flux:select.option>
                <flux:select.option value="approved">{{ __('admin.third_party_nodes.approved') }}</flux:select.option>
                <flux:select.option value="manual">{{ __('admin.third_party_nodes.manually_installed') }}</flux:select.option>
                <flux:select.option value="development">{{ __('admin.third_party_nodes.in_development') }}</flux:select.option>
            </flux:select>
        </div>

        <flux:table :paginate="$this->packages" data-test="packages">
            <flux:table.columns>
                <flux:table.column sortable :sorted="$sortBy === 'label'" :direction="$sortDirection" wire:click="sort('label')">{{ __('admin.third_party_nodes.package') }}</flux:table.column>
                <flux:table.column sortable :sorted="$sortBy === 'version'" :direction="$sortDirection" wire:click="sort('version')">{{ __('admin.third_party_nodes.version') }}</flux:table.column>
                <flux:table.column>{{ __('admin.third_party_nodes.adds') }}</flux:table.column>
                <flux:table.column sortable :sorted="$sortBy === 'workflows'" :direction="$sortDirection" wire:click="sort('workflows')">{{ __('admin.third_party_nodes.used_by') }}</flux:table.column>
                <flux:table.column align="end">{{ __('admin.third_party_nodes.enabled') }}</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($this->packages as $package)
                    <flux:table.row :key="$package['name']" data-test="package-{{ $package['name'] }}">
                        <flux:table.cell>
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-medium text-zinc-800 dark:text-white">{{ $package['label'] }}</span>
                                @if ($package['development'])
                                    <flux:tooltip :content="__($package['manual'] ? 'admin.third_party_nodes.in_development_help' : 'admin.third_party_nodes.in_development_approved_help')">
                                        <flux:badge size="sm" data-test="in-development">{{ __('admin.third_party_nodes.in_development') }}</flux:badge>
                                    </flux:tooltip>
                                @elseif ($package['manual'])
                                    <flux:tooltip :content="__('admin.third_party_nodes.manually_installed_help')">
                                        <flux:badge size="sm" data-test="manually-installed">{{ __('admin.third_party_nodes.manually_installed') }}</flux:badge>
                                    </flux:tooltip>
                                @endif
                            </div>
                            <div class="font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $package['composer'] }}</div>
                            @if ($package['description'] !== '')
                                <flux:text class="mt-1 max-w-md whitespace-normal text-xs">{{ $package['description'] }}</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell class="font-mono text-xs">{{ $package['version'] ?? '—' }}</flux:table.cell>
                        <flux:table.cell>
                            @php($more = array_slice($package['adds'], self::ADDS_SHOWN))
                            <div class="flex max-w-sm flex-wrap items-center gap-1.5" data-test="package-adds">
                                @foreach (array_slice($package['adds'], 0, self::ADDS_SHOWN) as $added)
                                    <flux:badge size="sm">{{ $added }}</flux:badge>
                                @endforeach
                                @if ($more !== [])
                                    <flux:tooltip interactive>
                                        <button type="button" class="cursor-default text-xs text-zinc-500 underline decoration-dotted underline-offset-2 dark:text-zinc-400" data-test="package-adds-more">{{ __('admin.third_party_nodes.and_more', ['count' => count($more)]) }}</button>
                                        <flux:tooltip.content class="max-w-xs">
                                            <ul class="space-y-0.5">
                                                @foreach ($more as $added)
                                                    <li>{{ $added }}</li>
                                                @endforeach
                                            </ul>
                                        </flux:tooltip.content>
                                    </flux:tooltip>
                                @endif
                            </div>
                        </flux:table.cell>
                        <flux:table.cell data-test="package-usage">
                            @if ($package['workflows'] === 0)
                                <flux:badge size="sm" color="zinc">{{ __('admin.third_party_nodes.unused') }}</flux:badge>
                            @else
                                <flux:tooltip interactive>
                                    <flux:badge as="button" size="sm" color="blue" icon="share">{{ trans_choice('admin.third_party_nodes.workflow_count', $package['workflows'], ['count' => $package['workflows']]) }}</flux:badge>
                                    <flux:tooltip.content class="max-w-xs">
                                        <ul class="space-y-0.5">
                                            @foreach ($this->workflowsByPackage[$package['name']] as $workflow)
                                                <li wire:key="usage-{{ $package['name'] }}-{{ $workflow->id }}">
                                                    <a href="{{ route('workspaces.workflows.edit', [$workflow->workspace, $workflow]) }}" wire:navigate class="wrap-anywhere hover:underline">{{ $workflow->name }}</a>
                                                </li>
                                            @endforeach
                                        </ul>
                                    </flux:tooltip.content>
                                </flux:tooltip>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell align="end">
                            @php($label = __('admin.third_party_nodes.package_is_enabled', ['package' => $package['label']]))
                            {{-- The key changes with the state, so a switch the browser flipped is drawn again from what was saved. --}}
                            <div wire:key="switch-{{ $package['name'] }}-{{ $package['enabled'] ? 'on' : 'off' }}">
                            @if ($package['manual'])
                                <flux:switch checked disabled :aria-label="$label" data-test="package-switch" />
                            @elseif (! $package['enabled'])
                                <flux:switch wire:click="turnOn({{ \Illuminate\Support\Js::from($package['name']) }})" :aria-label="$label" data-test="package-switch" />
                            @elseif ($package['workflows'] === 0)
                                <flux:switch checked wire:click="turnOff({{ \Illuminate\Support\Js::from($package['name']) }})" :aria-label="$label" data-test="package-switch" />
                            @else
                                {{-- Goes back to enabled when the confirmation is cancelled. --}}
                                <flux:switch checked :aria-label="$label" data-test="package-switch"
                                    x-on:click.prevent="$confirm({{ \Illuminate\Support\Js::from(['title' => __('admin.third_party_nodes.disable_package', ['package' => $package['label']]), 'message' => trans_choice('admin.third_party_nodes.disable_message', $package['workflows'], ['count' => $package['workflows']]), 'confirm' => __('admin.third_party_nodes.disable'), 'danger' => true]) }}).then((ok) => ok ? $wire.turnOff({{ \Illuminate\Support\Js::from($package['name']) }}) : ($el.checked = true))" />
                            @endif
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="5" class="text-center text-zinc-500">{{ __($this->all === [] ? 'admin.third_party_nodes.no_packages_yet' : 'admin.third_party_nodes.no_matching_packages') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </x-pages::admin.layout>
</section>
