<?php

use App\Credentials\CredentialType;
use App\Engine\NodePackage;
use App\Engine\NodePackages;
use App\Engine\NodeRegistry;
use App\Engine\ImportedApis;
use App\Models\ApiImport;
use App\Models\Organization;
use App\Support\OpenApi\OpenApiReader;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use App\Models\Workflow;
use App\Support\Audit;
use Flux\Flux;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

new class extends Component {
    use WithFileUploads, WithPagination;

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

    /**
     * @var TemporaryUploadedFile|null
     */
    public $importFile = null;

    /**
     * The file that was read, kept in the cache under this key until it is
     * imported, so the page doesn't carry it.
     */
    public ?string $importKey = null;

    /**
     * What the file holds, to choose from before importing.
     *
     * @var array{name?: string, auth?: string|null, warnings?: list<string>, operations?: list<array{key: string, method: string, path: string, label: string, status?: string}>}
     */
    public array $importPreview = [];

    public string $apiName = '';

    public string $apiBaseUrl = '';

    /**
     * The keys of the operations to offer as nodes.
     *
     * @var list<string>
     */
    public array $apiOperations = [];

    /**
     * The GET operations that can be offered as triggers, by key: whether
     * each one is, where its list is in the answer, and which field
     * identifies an item.
     *
     * @var array<string, array{offered: bool, list_path: string, id_path: string}>
     */
    public array $apiTriggers = [];

    /**
     * The import being edited, or null when one is being added.
     */
    public ?int $editingImport = null;

    /**
     * The organization's imported APIs, with how many workflows use each.
     *
     * @return list<array{id: int, name: string, base_url: string, offered: list<string>, operations: int, actions: int, triggers: int, workflows: list<Workflow>}>
     */
    #[Computed]
    public function imports(): array
    {
        $organization = Organization::current();
        $usage = app(ImportedApis::class)->workflowsUsing($organization);

        return $organization->apiImports()->with(['operations' => fn ($query) => $query->orderBy('id')])->orderBy('name')->get()
            ->map(fn (ApiImport $import) => [
                'id' => $import->id,
                'name' => $import->name,
                'base_url' => $import->base_url,
                'offered' => [
                    ...$import->operations->filter(fn ($operation) => $operation->trigger_enabled && $operation->canBeTrigger())->map(fn ($operation) => __('imports.trigger.label', ['operation' => $operation->label]))->values()->all(),
                    ...$import->operations->where('enabled', true)->pluck('label')->values()->all(),
                ],
                'operations' => $import->operations->count(),
                'actions' => $import->operations->where('enabled', true)->count(),
                'triggers' => $import->operations->filter(fn ($operation) => $operation->trigger_enabled && $operation->canBeTrigger())->count(),
                'workflows' => $usage[$import->id] ?? [],
            ])->all();
    }

    public function startImport(): void
    {
        $this->authorize('org-admin');
        $this->resetImport();
        Flux::modal('import-api')->show();
    }

    /**
     * Read a file as soon as it is chosen.
     */
    public function updatedImportFile(): void
    {
        if ($this->importFile !== null) {
            $this->readImport(app(OpenApiReader::class));
        }
    }

    /**
     * Read the uploaded file and show what it holds.
     */
    public function readImport(OpenApiReader $reader): void
    {
        $this->authorize('org-admin');

        $this->validate(['importFile' => ['required', 'file', 'max:'.(OpenApiReader::MAX_BYTES / 1024)]]);

        try {
            $document = (string) file_get_contents($this->importFile->getRealPath());
            $api = $reader->read($document);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['importFile' => $e->getMessage()]);
        }

        $this->importKey = (string) Str::uuid();
        Cache::put("api-import:{$this->importKey}", $document, now()->addMinutes(30));

        if ($this->editingImport !== null) {
            $this->previewNewerFile($api);

            return;
        }

        $this->importPreview = [
            'name' => $api['name'],
            'auth' => $this->authLabel($api['auth']['credential_type'] ?? null),
            'warnings' => $api['warnings'],
            'operations' => array_map(fn (array $operation) => array_intersect_key($operation, array_flip(['key', 'method', 'path', 'label'])), $api['operations']),
        ];
        $this->apiName = $api['name'];
        $this->apiBaseUrl = $api['base_url'];
        $this->apiOperations = array_column($api['operations'], 'key');
        $this->apiTriggers = [];

        foreach ($api['operations'] as $operation) {
            if ($operation['method'] === 'GET') {
                $this->apiTriggers[$operation['key']] = $this->triggerChoice($operation['trigger'], offered: trim($operation['trigger']['id_path'] ?? '') !== '');
            }
        }
    }

    /**
     * How a GET operation's trigger starts out in the dialog.
     *
     * @param  array{list_path?: string, id_path?: string}|null  $settings
     * @return array{offered: bool, list_path: string, id_path: string}
     */
    protected function triggerChoice(?array $settings, bool $offered): array
    {
        return ['offered' => $offered, 'list_path' => (string) ($settings['list_path'] ?? ''), 'id_path' => (string) ($settings['id_path'] ?? '')];
    }

    /**
     * The triggers checked in the dialog, by operation key, with their settings.
     *
     * @return array<string, array{list_path: string, id_path: string}>
     */
    protected function offeredTriggers(): array
    {
        return collect($this->apiTriggers)
            ->filter(fn (array $trigger) => (bool) $trigger['offered'])
            ->map(fn (array $trigger) => ['list_path' => trim((string) $trigger['list_path']), 'id_path' => trim((string) $trigger['id_path'])])
            ->all();
    }

    public function saveImport(ImportedApis $apis): void
    {
        $this->authorize('org-admin');
        $this->validateApi();

        $document = $this->importKey ? Cache::get("api-import:{$this->importKey}") : null;

        if (! is_string($document)) {
            $this->resetImport();
            throw ValidationException::withMessages(['importFile' => __('admin.third_party_nodes.read_the_file_again')]);
        }

        $import = $apis->import(Organization::current(), $document, $this->apiName, $this->apiBaseUrl, $this->apiOperations, $this->offeredTriggers())['import'];
        Cache::forget("api-import:{$this->importKey}");
        Audit::record('api_import.imported', $import, metadata: ['operations' => count($this->apiOperations), 'triggers' => count($this->offeredTriggers())], label: $import->name);

        Flux::modal('import-api')->close();
        Flux::toast(variant: 'success', text: __('admin.third_party_nodes.api_imported', ['name' => $import->name]));
        $this->resetImport();
        unset($this->imports);
    }

    /**
     * Show what a newer file changes: operations still in it take their new
     * definition and keep whether they are checked in the dialog, new ones
     * are added unchecked, and ones it no longer has are kept and marked.
     *
     * @param  array{auth: array<string, mixed>|null, warnings: list<string>, operations: list<array{key: string, method: string, path: string, label: string}>}  $api
     */
    protected function previewNewerFile(array $api): void
    {
        $import = Organization::current()->apiImports()->with(['operations' => fn ($query) => $query->orderBy('id')])->findOrFail($this->editingImport);
        $existing = $import->operations->keyBy('key');
        $inFile = array_column($api['operations'], 'key');
        $operations = [];

        $triggers = [];

        foreach ($api['operations'] as $operation) {
            $operations[] = [
                ...array_intersect_key($operation, array_flip(['key', 'method', 'path', 'label'])),
                'status' => $existing->has($operation['key']) ? '' : 'new',
            ];

            if ($operation['method'] === 'GET') {
                $chosen = $existing->has($operation['key']) ? ($this->apiTriggers[$operation['key']] ?? null) : null;
                $triggers[$operation['key']] = $chosen !== null && trim($chosen['id_path']) !== ''
                    ? $chosen
                    : $this->triggerChoice($operation['trigger'], offered: (bool) ($chosen['offered'] ?? false));
            }
        }

        // Eloquent's except() goes by model ID, so filter by operation key here.
        foreach ($import->operations->reject(fn ($operation) => in_array($operation->key, $inFile, true)) as $operation) {
            $operations[] = [...$operation->only(['key', 'method', 'path', 'label']), 'status' => 'removed'];

            if ($operation->method === 'GET') {
                $triggers[$operation->key] = $this->apiTriggers[$operation->key] ?? $this->triggerChoice($operation->trigger, offered: $operation->trigger_enabled);
            }
        }

        $this->importPreview = [
            'name' => $import->name,
            'auth' => $this->authLabel($api['auth']['credential_type'] ?? null),
            'warnings' => $api['warnings'],
            'operations' => $operations,
        ];
        $this->apiOperations = array_values(array_intersect(array_column($operations, 'key'), $this->apiOperations));
        $this->apiTriggers = $triggers;
        $this->importFile = null;
    }

    public function editImport(int $id): void
    {
        $this->authorize('org-admin');

        $import = Organization::current()->apiImports()->with(['operations' => fn ($query) => $query->orderBy('id')])->findOrFail($id);

        $this->resetImport();
        $this->editingImport = $import->id;
        $this->apiName = $import->name;
        $this->apiBaseUrl = $import->base_url;
        $this->apiOperations = $import->operations->where('enabled', true)->pluck('key')->values()->all();
        $this->importPreview = [
            'name' => $import->name,
            'auth' => $this->authLabel($import->auth['credential_type'] ?? null),
            'warnings' => [],
            'operations' => $import->operations->map(fn ($operation) => [...$operation->only(['key', 'method', 'path', 'label']), 'status' => $operation->removed_upstream ? 'removed' : ''])->all(),
        ];
        $this->apiTriggers = $import->operations->where('method', 'GET')
            ->mapWithKeys(fn ($operation) => [$operation->key => $this->triggerChoice($operation->trigger, offered: $operation->trigger_enabled)])
            ->all();

        Flux::modal('import-api')->show();
    }

    public function saveEdit(ImportedApis $apis): void
    {
        $this->authorize('org-admin');
        $this->validateApi();

        $import = Organization::current()->apiImports()->findOrFail($this->editingImport);
        $changes = null;

        if ($this->importKey !== null) {
            $document = Cache::get("api-import:{$this->importKey}");

            if (! is_string($document)) {
                $this->importKey = null;
                throw ValidationException::withMessages(['importFile' => __('admin.third_party_nodes.read_the_file_again')]);
            }

            $changes = $apis->reimport($import, $document);
            Cache::forget("api-import:{$this->importKey}");
        }

        $import->update(['name' => $this->apiName, 'base_url' => rtrim($this->apiBaseUrl, '/')]);
        $import->operations()->update(['enabled' => false]);
        $import->operations()->whereIn('key', $this->apiOperations)->update(['enabled' => true]);
        $apis->offerTriggers($import, $this->offeredTriggers());
        Audit::record('api_import.updated', $import, metadata: [
            'operations' => count($this->apiOperations),
            'triggers' => count($this->offeredTriggers()),
            ...($changes ? ['from_newer_file' => true, 'added' => $changes['added'], 'removed' => $changes['removed']] : []),
        ], label: $import->name);

        Flux::modal('import-api')->close();
        Flux::toast(variant: 'success', text: __('admin.third_party_nodes.api_updated', ['name' => $import->name]));
        $this->resetImport();
        unset($this->imports);
    }

    public function deleteImport(int $id): void
    {
        $this->authorize('org-admin');

        $import = Organization::current()->apiImports()->findOrFail($id);
        Audit::record('api_import.deleted', $import, label: $import->name);
        $import->delete();

        Flux::toast(text: __('admin.third_party_nodes.api_deleted', ['name' => $import->name]));
        unset($this->imports);
    }

    protected function authLabel(?string $credentialType): ?string
    {
        return match ($credentialType) {
            'api_token' => __('admin.third_party_nodes.auth_api_token'),
            'http_basic' => __('admin.third_party_nodes.auth_http_basic'),
            'oauth2' => __('admin.third_party_nodes.auth_oauth2'),
            default => null,
        };
    }

    protected function validateApi(): void
    {
        $this->validate([
            'apiName' => ['required', 'string', 'max:200'],
            'apiBaseUrl' => ['required', 'url:http,https', 'max:2048'],
            'apiOperations' => ['array'],
            'apiOperations.*' => ['string', Rule::in(array_column($this->importPreview['operations'] ?? [], 'key'))],
            'apiTriggers' => ['array'],
            'apiTriggers.*.offered' => ['boolean'],
            'apiTriggers.*.list_path' => ['nullable', 'string', 'max:200'],
            'apiTriggers.*.id_path' => ['nullable', 'string', 'max:200', 'required_if_accepted:apiTriggers.*.offered'],
        ], ['apiTriggers.*.id_path.required_if_accepted' => __('admin.third_party_nodes.trigger_needs_item_id')], ['apiTriggers.*.id_path' => __('admin.third_party_nodes.trigger_item_id'), 'apiTriggers.*.list_path' => __('admin.third_party_nodes.trigger_list')]);

        $getOperations = array_column(array_filter($this->importPreview['operations'] ?? [], fn (array $operation) => $operation['method'] === 'GET'), 'key');

        if (array_diff(array_keys($this->apiTriggers), $getOperations) !== []) {
            throw ValidationException::withMessages(['apiTriggers' => __('admin.third_party_nodes.only_get_triggers')]);
        }
    }

    protected function resetImport(): void
    {
        $this->reset(['importFile', 'importKey', 'importPreview', 'apiName', 'apiBaseUrl', 'apiOperations', 'apiTriggers', 'editingImport']);
        $this->resetValidation();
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

        <div class="mt-12 space-y-4" data-test="imported-apis">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <flux:heading size="lg" level="2">{{ __('admin.third_party_nodes.imported_apis') }}</flux:heading>
                    <flux:subheading>{{ __('admin.third_party_nodes.imported_apis_help') }}</flux:subheading>
                </div>
                <flux:button variant="primary" icon="arrow-up-tray" wire:click="startImport" data-test="import-api">{{ __('admin.third_party_nodes.import_an_api') }}</flux:button>
            </div>

            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('admin.third_party_nodes.api') }}</flux:table.column>
                    <flux:table.column>{{ __('admin.third_party_nodes.offered_as_nodes') }}</flux:table.column>
                    <flux:table.column>{{ __('admin.third_party_nodes.used_by') }}</flux:table.column>
                    <flux:table.column></flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @forelse ($this->imports as $api)
                        <flux:table.row :key="'import-'.$api['id']" data-test="imported-api-{{ $api['id'] }}">
                            <flux:table.cell>
                                <div class="font-medium text-zinc-800 dark:text-white">{{ $api['name'] }}</div>
                                <div class="font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $api['base_url'] }}</div>
                            </flux:table.cell>
                            <flux:table.cell>
                                @php($more = array_slice($api['offered'], self::ADDS_SHOWN))
                                <div class="flex max-w-sm flex-wrap items-center gap-1.5">
                                    @forelse (array_slice($api['offered'], 0, self::ADDS_SHOWN) as $label)
                                        <flux:badge size="sm">{{ $label }}</flux:badge>
                                    @empty
                                        <flux:text class="text-xs">{{ __('admin.third_party_nodes.no_operations_offered') }}</flux:text>
                                    @endforelse
                                    @if ($more !== [])
                                        <flux:tooltip interactive>
                                            <button type="button" class="cursor-default text-xs text-zinc-500 underline decoration-dotted underline-offset-2 dark:text-zinc-400">{{ __('admin.third_party_nodes.and_more', ['count' => count($more)]) }}</button>
                                            <flux:tooltip.content class="max-w-xs">
                                                <ul class="space-y-0.5">
                                                    @foreach ($more as $label)
                                                        <li>{{ $label }}</li>
                                                    @endforeach
                                                </ul>
                                            </flux:tooltip.content>
                                        </flux:tooltip>
                                    @endif
                                </div>
                                <flux:text class="mt-1 text-xs">{{ __('admin.third_party_nodes.offered_of', ['offered' => $api['actions'], 'total' => $api['operations']]) }}@if ($api['triggers'] > 0) · {{ trans_choice('admin.third_party_nodes.trigger_count', $api['triggers'], ['count' => $api['triggers']]) }}@endif</flux:text>
                            </flux:table.cell>
                            <flux:table.cell>
                                @if ($api['workflows'] === [])
                                    <flux:badge size="sm" color="zinc">{{ __('admin.third_party_nodes.unused') }}</flux:badge>
                                @else
                                    <flux:tooltip interactive>
                                        <flux:badge as="button" size="sm" color="blue" icon="share">{{ trans_choice('admin.third_party_nodes.workflow_count', count($api['workflows']), ['count' => count($api['workflows'])]) }}</flux:badge>
                                        <flux:tooltip.content class="max-w-xs">
                                            <ul class="space-y-0.5">
                                                @foreach ($api['workflows'] as $workflow)
                                                    <li wire:key="import-usage-{{ $api['id'] }}-{{ $workflow->id }}">
                                                        <a href="{{ route('workspaces.workflows.edit', [$workflow->workspace, $workflow]) }}" wire:navigate class="wrap-anywhere hover:underline">{{ $workflow->name }}</a>
                                                    </li>
                                                @endforeach
                                            </ul>
                                        </flux:tooltip.content>
                                    </flux:tooltip>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell align="end">
                                <flux:button size="sm" variant="ghost" icon="pencil-square" wire:click="editImport({{ $api['id'] }})" :aria-label="__('common.edit')" data-test="edit-import" />
                                <flux:button size="sm" variant="ghost" icon="trash" :aria-label="__('common.delete')" data-test="delete-import"
                                    x-on:click="$confirm({{ \Illuminate\Support\Js::from(['title' => __('admin.third_party_nodes.delete_api', ['name' => $api['name']]), 'message' => $api['workflows'] === [] ? __('admin.third_party_nodes.delete_api_unused') : trans_choice('admin.third_party_nodes.delete_api_used', count($api['workflows']), ['count' => count($api['workflows'])]), 'confirm' => __('common.delete')]) }}).then((ok) => ok && $wire.deleteImport({{ $api['id'] }}))" />
                            </flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="4" class="text-center text-zinc-500">{{ __('admin.third_party_nodes.no_imported_apis') }}</flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </div>

        <flux:modal name="import-api" class="md:w-xl" data-test="import-api-modal">
            @if ($importPreview === [])
                <div class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ __('admin.third_party_nodes.import_an_api') }}</flux:heading>
                        <flux:text class="mt-1">{{ __('admin.third_party_nodes.import_help') }}</flux:text>
                    </div>
                    <div class="space-y-2">
                        <flux:input type="file" wire:model="importFile" accept=".json,.yaml,.yml,application/json,application/yaml" :label="__('admin.third_party_nodes.openapi_file')" data-test="import-file" />
                        <flux:text wire:loading wire:target="importFile" class="text-xs">{{ __('admin.third_party_nodes.reading_file') }}</flux:text>
                    </div>
                    <div class="flex justify-end gap-2">
                        <flux:modal.close><flux:button variant="ghost">{{ __('common.cancel') }}</flux:button></flux:modal.close>
                    </div>
                </div>
            @else
                <form wire:submit="{{ $editingImport ? 'saveEdit' : 'saveImport' }}" class="space-y-6">
                    <flux:heading size="lg" class="pe-8">{{ $editingImport ? __('admin.third_party_nodes.edit_api', ['name' => $importPreview['name']]) : __('admin.third_party_nodes.import_an_api') }}</flux:heading>
                    @if ($editingImport && $importKey !== null)
                        <flux:callout icon="information-circle" data-test="newer-file-read">
                            <flux:callout.text>{{ __('admin.third_party_nodes.newer_file_read') }}</flux:callout.text>
                        </flux:callout>
                    @endif

                    @if (($importPreview['warnings'] ?? []) !== [])
                        <flux:callout variant="warning" icon="exclamation-triangle" data-test="import-warnings">
                            <flux:callout.text>
                                <ul class="list-disc space-y-0.5 ps-4">
                                    @foreach ($importPreview['warnings'] as $warning)
                                        <li>{{ $warning }}</li>
                                    @endforeach
                                </ul>
                            </flux:callout.text>
                        </flux:callout>
                    @endif

                    <flux:input wire:model="apiName" :label="__('common.name')" required />
                    <flux:input wire:model="apiBaseUrl" type="url" class="font-mono" :label="__('admin.third_party_nodes.base_url')" :description="__('admin.third_party_nodes.base_url_help')" required />
                    <div>
                        <flux:heading size="sm">{{ __('admin.third_party_nodes.signs_in_with') }}</flux:heading>
                        <flux:text class="text-sm">{{ $importPreview['auth'] ?? __('admin.third_party_nodes.no_sign_in') }}</flux:text>
                    </div>

                    {{-- Actions, triggers, and the API's file are tabs; a tab with a problem opens when the dialog is sent --}}
                    @php($importTabs = ['actions', ...($apiTriggers === [] ? [] : ['triggers']), ...($editingImport ? ['file'] : [])])
                    @php($invalidTab = match (true) {
                        $errors->has('apiTriggers') || $errors->has('apiTriggers.*') => 'triggers',
                        $editingImport && $errors->has('importFile') => 'file',
                        default => null,
                    })
                    @php($tabLabels = ['actions' => __('admin.third_party_nodes.actions'), 'triggers' => __('admin.third_party_nodes.triggers'), 'file' => __('admin.third_party_nodes.openapi_file')])
                    <div wire:key="import-tabs-{{ $editingImport ?? 'new' }}-{{ $importKey ?? 'saved' }}" x-data="{ importTab: 'actions' }">
                        @if (count($importTabs) > 1)
                            <div class="mb-4 border-b border-zinc-200 dark:border-zinc-700">
                                <flux:navbar class="-mb-px" role="tablist" :aria-label="__('admin.third_party_nodes.import_tabs')" data-test="import-tabs">
                                    @foreach ($importTabs as $tab)
                                        <flux:navbar.item role="tab" id="import-tab-{{ $tab }}" aria-controls="import-panel-{{ $tab }}" x-on:click="importTab = '{{ $tab }}'"
                                            x-bind:data-current="importTab === '{{ $tab }}'" x-bind:aria-selected="importTab === '{{ $tab }}' ? 'true' : 'false'" data-test="import-tab-{{ $tab }}">
                                            {{ $tabLabels[$tab] }}
                                            @if ($tab === $invalidTab)
                                                <flux:icon.exclamation-circle variant="micro" class="ms-1 inline text-red-500 dark:text-red-400" />
                                            @endif
                                        </flux:navbar.item>
                                    @endforeach
                                </flux:navbar>
                            </div>
                        @endif
                        @if ($invalidTab !== null)
                            <span hidden x-init="importTab = '{{ $invalidTab }}'" data-test="open-{{ $invalidTab }}-tab"></span>
                        @endif

                        <div id="import-panel-actions" role="tabpanel" aria-labelledby="import-tab-actions" x-show="importTab === 'actions'" class="space-y-2" data-test="import-panel-actions">
                            <div class="flex items-end justify-between gap-2">
                                <div>
                                    @if (count($importTabs) === 1)
                                        <flux:heading size="sm">{{ __('admin.third_party_nodes.actions') }}</flux:heading>
                                    @endif
                                    <flux:text class="text-xs">{{ __('admin.third_party_nodes.actions_help') }}</flux:text>
                                </div>
                                <div class="flex gap-1">
                                    <flux:button size="xs" variant="subtle" wire:click="$set('apiOperations', {{ \Illuminate\Support\Js::from(array_column($importPreview['operations'], 'key')) }})">{{ __('admin.third_party_nodes.select_all') }}</flux:button>
                                    <flux:button size="xs" variant="subtle" wire:click="$set('apiOperations', [])">{{ __('admin.third_party_nodes.select_none') }}</flux:button>
                                </div>
                            </div>
                            <div class="max-h-72 space-y-1 overflow-y-auto rounded-lg border border-zinc-200 p-2 dark:border-zinc-700" data-test="import-operations">
                                @foreach ($importPreview['operations'] as $operation)
                                    <label wire:key="operation-{{ $operation['key'] }}" class="flex cursor-pointer items-start gap-3 rounded-md px-2 py-1.5 hover:bg-zinc-50 dark:hover:bg-zinc-800">
                                        <flux:checkbox wire:model="apiOperations" :value="$operation['key']" class="mt-0.5" />
                                        <span class="min-w-0">
                                            <span class="flex flex-wrap items-center gap-1.5 text-sm text-zinc-800 dark:text-white">
                                                {{ $operation['label'] }}
                                                @if (($operation['status'] ?? '') === 'new')
                                                    <flux:badge size="sm" data-test="operation-new">{{ __('admin.third_party_nodes.operation_new') }}</flux:badge>
                                                @elseif (($operation['status'] ?? '') === 'removed')
                                                    <flux:tooltip :content="__('admin.third_party_nodes.operation_removed_help')">
                                                        <flux:badge size="sm" color="amber" data-test="operation-removed">{{ __('admin.third_party_nodes.operation_removed') }}</flux:badge>
                                                    </flux:tooltip>
                                                @endif
                                            </span>
                                            <span class="block truncate font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $operation['method'] }} {{ $operation['path'] }}</span>
                                        </span>
                                    </label>
                                @endforeach
                            </div>
                            <flux:error name="apiOperations" />
                        </div>

                        @if ($apiTriggers !== [])
                            <div id="import-panel-triggers" role="tabpanel" aria-labelledby="import-tab-triggers" x-show="importTab === 'triggers'" x-cloak class="space-y-2" data-test="import-panel-triggers">
                                <flux:text class="text-xs">{{ __('admin.third_party_nodes.triggers_help') }}</flux:text>
                                <div class="max-h-72 space-y-1 overflow-y-auto rounded-lg border border-zinc-200 p-2 dark:border-zinc-700" data-test="import-triggers">
                                    @foreach (collect($importPreview['operations'])->whereIn('key', array_keys($apiTriggers)) as $operation)
                                        <div wire:key="trigger-{{ $operation['key'] }}" class="rounded-md px-2 py-1.5">
                                            <label class="flex cursor-pointer items-start gap-3">
                                                <flux:checkbox wire:model.live="apiTriggers.{{ $operation['key'] }}.offered" class="mt-0.5" data-test="trigger-{{ $operation['key'] }}" />
                                                <span class="min-w-0">
                                                    <span class="block text-sm text-zinc-800 dark:text-white">{{ __('imports.trigger.label', ['operation' => $operation['label']]) }}</span>
                                                    <span class="block truncate font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $operation['method'] }} {{ $operation['path'] }}</span>
                                                </span>
                                            </label>
                                            @if ($apiTriggers[$operation['key']]['offered'] ?? false)
                                                <div class="mt-2 grid grid-cols-2 gap-2 ps-7">
                                                    <flux:input size="sm" class="font-mono" wire:model="apiTriggers.{{ $operation['key'] }}.list_path" :label="__('admin.third_party_nodes.trigger_list')" :placeholder="__('admin.third_party_nodes.trigger_list_placeholder')" />
                                                    <flux:input size="sm" class="font-mono" wire:model="apiTriggers.{{ $operation['key'] }}.id_path" :label="__('admin.third_party_nodes.trigger_item_id')" placeholder="id" />
                                                </div>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                                <flux:error name="apiTriggers" :deep="false" />
                            </div>
                        @endif

                        @if ($editingImport)
                            <div id="import-panel-file" role="tabpanel" aria-labelledby="import-tab-file" x-show="importTab === 'file'" x-cloak class="space-y-4" data-test="import-panel-file">
                                <flux:text class="text-xs">{{ __('admin.third_party_nodes.update_help') }}</flux:text>
                                <div class="space-y-2">
                                    <flux:input type="file" wire:model="importFile" accept=".json,.yaml,.yml,application/json,application/yaml" :label="__('admin.third_party_nodes.updated_file')" data-test="import-file" />
                                    <flux:text wire:loading wire:target="importFile" class="text-xs">{{ __('admin.third_party_nodes.reading_file') }}</flux:text>
                                </div>
                            </div>
                        @endif
                    </div>

                    <div class="flex justify-end gap-2">
                        <flux:modal.close><flux:button variant="ghost">{{ __('common.cancel') }}</flux:button></flux:modal.close>
                        <flux:button type="submit" variant="primary" data-test="save-import">{{ $editingImport ? __('common.save') : __('admin.third_party_nodes.import') }}</flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>
    </x-pages::admin.layout>
</section>
