<?php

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
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithFileUploads;

new class extends Component {
    use WithFileUploads;

    /**
     * How many of an imported API's nodes the table names before the rest
     * go behind "and N more".
     */
    public const ADDS_SHOWN = 5;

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
     * @var array{name?: string, auth?: string|null, warnings?: list<string>, actions?: list<array{key: string, method: string, path: string, label: string, status?: string}>}
     */
    public array $importPreview = [];

    public string $apiName = '';

    public string $apiBaseUrl = '';

    /**
     * The keys of the actions to offer as nodes.
     *
     * @var list<string>
     */
    public array $apiActions = [];

    /**
     * The GET actions that can be offered as triggers, by key: whether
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
     * @return list<array{id: int, name: string, base_url: string, offered: list<string>, total: int, actions: int, triggers: int, workflows: list<Workflow>}>
     */
    #[Computed]
    public function imports(): array
    {
        $organization = Organization::current();
        $usage = app(ImportedApis::class)->workflowsUsing($organization);

        return $organization->apiImports()->with(['actions' => fn ($query) => $query->orderBy('id')])->orderBy('name')->get()
            ->map(fn (ApiImport $import) => [
                'id' => $import->id,
                'name' => $import->name,
                'base_url' => $import->base_url,
                'offered' => [
                    ...$import->actions->filter(fn ($action) => $action->trigger_enabled && $action->canBeTrigger())->map(fn ($action) => __('imports.trigger.label', ['action' => $action->label]))->values()->all(),
                    ...$import->actions->where('enabled', true)->pluck('label')->values()->all(),
                ],
                'total' => $import->actions->count(),
                'actions' => $import->actions->where('enabled', true)->count(),
                'triggers' => $import->actions->filter(fn ($action) => $action->trigger_enabled && $action->canBeTrigger())->count(),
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
            'actions' => array_map(fn (array $action) => array_intersect_key($action, array_flip(['key', 'method', 'path', 'label'])), $api['actions']),
        ];
        $this->apiName = $api['name'];
        $this->apiBaseUrl = $api['base_url'];
        $this->apiActions = array_column($api['actions'], 'key');
        $this->apiTriggers = [];

        foreach ($api['actions'] as $action) {
            if ($action['method'] === 'GET') {
                $this->apiTriggers[$action['key']] = $this->triggerChoice($action['trigger'], offered: trim($action['trigger']['id_path'] ?? '') !== '');
            }
        }
    }

    /**
     * How a GET action's trigger starts out in the dialog.
     *
     * @param  array{list_path?: string, id_path?: string}|null  $settings
     * @return array{offered: bool, list_path: string, id_path: string}
     */
    protected function triggerChoice(?array $settings, bool $offered): array
    {
        return ['offered' => $offered, 'list_path' => (string) ($settings['list_path'] ?? ''), 'id_path' => (string) ($settings['id_path'] ?? '')];
    }

    /**
     * The triggers checked in the dialog, by action key, with their settings.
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
            throw ValidationException::withMessages(['importFile' => __('admin.custom_nodes.read_the_file_again')]);
        }

        $import = $apis->import(Organization::current(), $document, $this->apiName, $this->apiBaseUrl, $this->apiActions, $this->offeredTriggers())['import'];
        Cache::forget("api-import:{$this->importKey}");
        Audit::record('api_import.imported', $import, metadata: ['actions' => count($this->apiActions), 'triggers' => count($this->offeredTriggers())], label: $import->name);

        Flux::modal('import-api')->close();
        Flux::toast(variant: 'success', text: __('admin.custom_nodes.api_imported', ['name' => $import->name]));
        $this->resetImport();
        unset($this->imports);
    }

    /**
     * Show what a newer file changes: actions still in it take their new
     * definition and keep whether they are checked in the dialog, new ones
     * are added unchecked, and ones it no longer has are kept and marked.
     *
     * @param  array{auth: array<string, mixed>|null, warnings: list<string>, actions: list<array{key: string, method: string, path: string, label: string}>}  $api
     */
    protected function previewNewerFile(array $api): void
    {
        $import = Organization::current()->apiImports()->with(['actions' => fn ($query) => $query->orderBy('id')])->findOrFail($this->editingImport);
        $existing = $import->actions->keyBy('key');
        $inFile = array_column($api['actions'], 'key');
        $actions = [];

        $triggers = [];

        foreach ($api['actions'] as $action) {
            $actions[] = [
                ...array_intersect_key($action, array_flip(['key', 'method', 'path', 'label'])),
                'status' => $existing->has($action['key']) ? '' : 'new',
            ];

            if ($action['method'] === 'GET') {
                $chosen = $existing->has($action['key']) ? ($this->apiTriggers[$action['key']] ?? null) : null;
                $triggers[$action['key']] = $chosen !== null && trim($chosen['id_path']) !== ''
                    ? $chosen
                    : $this->triggerChoice($action['trigger'], offered: (bool) ($chosen['offered'] ?? false));
            }
        }

        // Eloquent's except() goes by model ID, so filter by action key here.
        foreach ($import->actions->reject(fn ($action) => in_array($action->key, $inFile, true)) as $action) {
            $actions[] = [...$action->only(['key', 'method', 'path', 'label']), 'status' => 'removed'];

            if ($action->method === 'GET') {
                $triggers[$action->key] = $this->apiTriggers[$action->key] ?? $this->triggerChoice($action->trigger, offered: $action->trigger_enabled);
            }
        }

        $this->importPreview = [
            'name' => $import->name,
            'auth' => $this->authLabel($api['auth']['credential_type'] ?? null),
            'warnings' => $api['warnings'],
            'actions' => $actions,
        ];
        $this->apiActions = array_values(array_intersect(array_column($actions, 'key'), $this->apiActions));
        $this->apiTriggers = $triggers;
        $this->importFile = null;
    }

    public function editImport(int $id): void
    {
        $this->authorize('org-admin');

        $import = Organization::current()->apiImports()->with(['actions' => fn ($query) => $query->orderBy('id')])->findOrFail($id);

        $this->resetImport();
        $this->editingImport = $import->id;
        $this->apiName = $import->name;
        $this->apiBaseUrl = $import->base_url;
        $this->apiActions = $import->actions->where('enabled', true)->pluck('key')->values()->all();
        $this->importPreview = [
            'name' => $import->name,
            'auth' => $this->authLabel($import->auth['credential_type'] ?? null),
            'warnings' => [],
            'actions' => $import->actions->map(fn ($action) => [...$action->only(['key', 'method', 'path', 'label']), 'status' => $action->removed_upstream ? 'removed' : ''])->all(),
        ];
        $this->apiTriggers = $import->actions->where('method', 'GET')
            ->mapWithKeys(fn ($action) => [$action->key => $this->triggerChoice($action->trigger, offered: $action->trigger_enabled)])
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
                throw ValidationException::withMessages(['importFile' => __('admin.custom_nodes.read_the_file_again')]);
            }

            $changes = $apis->reimport($import, $document);
            Cache::forget("api-import:{$this->importKey}");
        }

        $import->update(['name' => $this->apiName, 'base_url' => rtrim($this->apiBaseUrl, '/')]);
        $import->actions()->update(['enabled' => false]);
        $import->actions()->whereIn('key', $this->apiActions)->update(['enabled' => true]);
        $apis->offerTriggers($import, $this->offeredTriggers());
        Audit::record('api_import.updated', $import, metadata: [
            'actions' => count($this->apiActions),
            'triggers' => count($this->offeredTriggers()),
            ...($changes ? ['from_newer_file' => true, 'added' => $changes['added'], 'removed' => $changes['removed']] : []),
        ], label: $import->name);

        Flux::modal('import-api')->close();
        Flux::toast(variant: 'success', text: __('admin.custom_nodes.api_updated', ['name' => $import->name]));
        $this->resetImport();
        unset($this->imports);
    }

    public function deleteImport(int $id): void
    {
        $this->authorize('org-admin');

        $import = Organization::current()->apiImports()->findOrFail($id);
        Audit::record('api_import.deleted', $import, label: $import->name);
        $import->delete();

        Flux::toast(text: __('admin.custom_nodes.api_deleted', ['name' => $import->name]));
        unset($this->imports);
    }

    protected function authLabel(?string $credentialType): ?string
    {
        return match ($credentialType) {
            'api_token' => __('admin.custom_nodes.auth_api_token'),
            'http_basic' => __('admin.custom_nodes.auth_http_basic'),
            'oauth2' => __('admin.custom_nodes.auth_oauth2'),
            default => null,
        };
    }

    protected function validateApi(): void
    {
        $this->validate([
            'apiName' => ['required', 'string', 'max:200'],
            'apiBaseUrl' => ['required', 'url:http,https', 'max:2048'],
            'apiActions' => ['array'],
            'apiActions.*' => ['string', Rule::in(array_column($this->importPreview['actions'] ?? [], 'key'))],
            'apiTriggers' => ['array'],
            'apiTriggers.*.offered' => ['boolean'],
            'apiTriggers.*.list_path' => ['nullable', 'string', 'max:200'],
            'apiTriggers.*.id_path' => ['nullable', 'string', 'max:200', 'required_if_accepted:apiTriggers.*.offered'],
        ], ['apiTriggers.*.id_path.required_if_accepted' => __('admin.custom_nodes.trigger_needs_item_id')], ['apiTriggers.*.id_path' => __('admin.custom_nodes.trigger_item_id'), 'apiTriggers.*.list_path' => __('admin.custom_nodes.trigger_list')]);

        $getActions = array_column(array_filter($this->importPreview['actions'] ?? [], fn (array $action) => $action['method'] === 'GET'), 'key');

        if (array_diff(array_keys($this->apiTriggers), $getActions) !== []) {
            throw ValidationException::withMessages(['apiTriggers' => __('admin.custom_nodes.only_get_triggers')]);
        }
    }

    protected function resetImport(): void
    {
        $this->reset(['importFile', 'importKey', 'importPreview', 'apiName', 'apiBaseUrl', 'apiActions', 'apiTriggers', 'editingImport']);
        $this->resetValidation();
    }

    public function render()
    {
        return $this->view()->title(__('admin.custom_nodes.title'));
    }
}; ?>

<section class="w-full">
    <x-pages::admin.layout :heading="__('admin.custom_nodes.title')" :subheading="__('admin.custom_nodes.subheading')">
        <div class="space-y-4" data-test="imported-apis">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <flux:heading size="lg" level="2">{{ __('admin.custom_nodes.imported_apis') }}</flux:heading>
                    <flux:subheading>{{ __('admin.custom_nodes.imported_apis_help') }}</flux:subheading>
                </div>
                <flux:button variant="primary" icon="arrow-up-tray" wire:click="startImport" data-test="import-api">{{ __('admin.custom_nodes.import_an_api') }}</flux:button>
            </div>

            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('admin.custom_nodes.api') }}</flux:table.column>
                    <flux:table.column>{{ __('admin.custom_nodes.offered_as_nodes') }}</flux:table.column>
                    <flux:table.column>{{ __('admin.custom_nodes.used_by') }}</flux:table.column>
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
                                        <flux:text class="text-xs">{{ __('admin.custom_nodes.no_actions_offered') }}</flux:text>
                                    @endforelse
                                    @if ($more !== [])
                                        <flux:tooltip interactive>
                                            <button type="button" class="cursor-default text-xs text-zinc-500 underline decoration-dotted underline-offset-2 dark:text-zinc-400">{{ __('admin.custom_nodes.and_more', ['count' => count($more)]) }}</button>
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
                                <flux:text class="mt-1 text-xs">{{ __('admin.custom_nodes.offered_of', ['offered' => $api['actions'], 'total' => $api['total']]) }}@if ($api['triggers'] > 0) · {{ trans_choice('admin.custom_nodes.trigger_count', $api['triggers'], ['count' => $api['triggers']]) }}@endif</flux:text>
                            </flux:table.cell>
                            <flux:table.cell>
                                @if ($api['workflows'] === [])
                                    <flux:badge size="sm" color="zinc">{{ __('admin.custom_nodes.unused') }}</flux:badge>
                                @else
                                    <flux:tooltip interactive>
                                        <flux:badge as="button" size="sm" color="blue" icon="share">{{ trans_choice('admin.custom_nodes.workflow_count', count($api['workflows']), ['count' => count($api['workflows'])]) }}</flux:badge>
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
                                    x-on:click="$confirm({{ \Illuminate\Support\Js::from(['title' => __('admin.custom_nodes.delete_api', ['name' => $api['name']]), 'message' => $api['workflows'] === [] ? __('admin.custom_nodes.delete_api_unused') : trans_choice('admin.custom_nodes.delete_api_used', count($api['workflows']), ['count' => count($api['workflows'])]), 'confirm' => __('common.delete')]) }}).then((ok) => ok && $wire.deleteImport({{ $api['id'] }}))" />
                            </flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="4" class="text-center text-zinc-500">{{ __('admin.custom_nodes.no_imported_apis') }}</flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </div>

        <flux:modal name="import-api" class="md:w-xl" data-test="import-api-modal">
            @if ($importPreview === [])
                <div class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ __('admin.custom_nodes.import_an_api') }}</flux:heading>
                        <flux:text class="mt-1">{{ __('admin.custom_nodes.import_help') }}</flux:text>
                    </div>
                    <div class="space-y-2">
                        <flux:input type="file" wire:model="importFile" accept=".json,.yaml,.yml,application/json,application/yaml" :label="__('admin.custom_nodes.openapi_file')" data-test="import-file" />
                        <flux:text wire:loading wire:target="importFile" class="text-xs">{{ __('admin.custom_nodes.reading_file') }}</flux:text>
                    </div>
                    <div class="flex justify-end gap-2">
                        <flux:modal.close><flux:button variant="ghost">{{ __('common.cancel') }}</flux:button></flux:modal.close>
                    </div>
                </div>
            @else
                <form wire:submit="{{ $editingImport ? 'saveEdit' : 'saveImport' }}" class="space-y-6">
                    <flux:heading size="lg" class="pe-8">{{ $editingImport ? __('admin.custom_nodes.edit_api', ['name' => $importPreview['name']]) : __('admin.custom_nodes.import_an_api') }}</flux:heading>
                    @if ($editingImport && $importKey !== null)
                        <flux:callout icon="information-circle" data-test="newer-file-read">
                            <flux:callout.text>{{ __('admin.custom_nodes.newer_file_read') }}</flux:callout.text>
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
                    <flux:input wire:model="apiBaseUrl" type="url" class="font-mono" :label="__('admin.custom_nodes.base_url')" :description="__('admin.custom_nodes.base_url_help')" required />
                    <div>
                        <flux:heading size="sm">{{ __('admin.custom_nodes.signs_in_with') }}</flux:heading>
                        <flux:text class="text-sm">{{ $importPreview['auth'] ?? __('admin.custom_nodes.no_sign_in') }}</flux:text>
                    </div>

                    {{-- Actions, triggers, and the API's file are tabs; a tab with a problem opens when the dialog is sent --}}
                    @php($importTabs = ['actions', ...($apiTriggers === [] ? [] : ['triggers']), ...($editingImport ? ['file'] : [])])
                    @php($invalidTab = match (true) {
                        $errors->has('apiTriggers') || $errors->has('apiTriggers.*') => 'triggers',
                        $editingImport && $errors->has('importFile') => 'file',
                        default => null,
                    })
                    @php($tabLabels = ['actions' => __('common.actions'), 'triggers' => __('common.triggers'), 'file' => __('admin.custom_nodes.openapi_file')])
                    <x-tabs :tabs="array_intersect_key($tabLabels, array_flip($importTabs))" :invalid="array_filter([$invalidTab])" :label="__('admin.custom_nodes.import_tabs')"
                        wire:key="import-tabs-{{ $editingImport ?? 'new' }}-{{ $importKey ?? 'saved' }}" data-test="import-tabs">
                        <x-tabs.panel name="actions" class="space-y-2" data-test="import-panel-actions">
                            <div class="flex items-end justify-between gap-2">
                                <div>
                                    @if (count($importTabs) === 1)
                                        <flux:heading size="sm">{{ __('common.actions') }}</flux:heading>
                                    @endif
                                    <flux:text class="text-xs">{{ __('admin.custom_nodes.actions_help') }}</flux:text>
                                </div>
                                <div class="flex gap-1">
                                    <flux:button size="xs" variant="subtle" wire:click="$set('apiActions', {{ \Illuminate\Support\Js::from(array_column($importPreview['actions'], 'key')) }})">{{ __('admin.custom_nodes.select_all') }}</flux:button>
                                    <flux:button size="xs" variant="subtle" wire:click="$set('apiActions', [])">{{ __('admin.custom_nodes.select_none') }}</flux:button>
                                </div>
                            </div>
                            <div class="max-h-72 space-y-1 overflow-y-auto rounded-lg border border-zinc-200 p-2 dark:border-zinc-700" data-test="import-actions">
                                @foreach ($importPreview['actions'] as $action)
                                    <label wire:key="action-{{ $action['key'] }}" class="flex cursor-pointer items-start gap-3 rounded-md px-2 py-1.5 hover:bg-zinc-50 dark:hover:bg-zinc-800">
                                        <flux:checkbox wire:model="apiActions" :value="$action['key']" class="mt-0.5" />
                                        <span class="min-w-0">
                                            <span class="flex flex-wrap items-center gap-1.5 text-sm text-zinc-800 dark:text-white">
                                                {{ $action['label'] }}
                                                @if (($action['status'] ?? '') === 'new')
                                                    <flux:badge size="sm" data-test="action-new">{{ __('admin.custom_nodes.action_new') }}</flux:badge>
                                                @elseif (($action['status'] ?? '') === 'removed')
                                                    <flux:tooltip :content="__('admin.custom_nodes.action_removed_help')">
                                                        <flux:badge size="sm" color="amber" data-test="action-removed">{{ __('admin.custom_nodes.action_removed') }}</flux:badge>
                                                    </flux:tooltip>
                                                @endif
                                            </span>
                                            <span class="block truncate font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $action['method'] }} {{ $action['path'] }}</span>
                                        </span>
                                    </label>
                                @endforeach
                            </div>
                            <flux:error name="apiActions" />
                        </x-tabs.panel>

                        @if ($apiTriggers !== [])
                            <x-tabs.panel name="triggers" class="space-y-2" data-test="import-panel-triggers">
                                <flux:text class="text-xs">{{ __('admin.custom_nodes.triggers_help') }}</flux:text>
                                <div class="max-h-72 space-y-1 overflow-y-auto rounded-lg border border-zinc-200 p-2 dark:border-zinc-700" data-test="import-triggers">
                                    @foreach (collect($importPreview['actions'])->whereIn('key', array_keys($apiTriggers)) as $action)
                                        <div wire:key="trigger-{{ $action['key'] }}" class="rounded-md px-2 py-1.5">
                                            <label class="flex cursor-pointer items-start gap-3">
                                                <flux:checkbox wire:model.live="apiTriggers.{{ $action['key'] }}.offered" class="mt-0.5" data-test="trigger-{{ $action['key'] }}" />
                                                <span class="min-w-0">
                                                    <span class="block text-sm text-zinc-800 dark:text-white">{{ __('imports.trigger.label', ['action' => $action['label']]) }}</span>
                                                    <span class="block truncate font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $action['method'] }} {{ $action['path'] }}</span>
                                                </span>
                                            </label>
                                            @if ($apiTriggers[$action['key']]['offered'] ?? false)
                                                <div class="mt-2 grid grid-cols-2 gap-2 ps-7">
                                                    <flux:input size="sm" class="font-mono" wire:model="apiTriggers.{{ $action['key'] }}.list_path" :label="__('admin.custom_nodes.trigger_list')" :placeholder="__('admin.custom_nodes.trigger_list_placeholder')" />
                                                    <flux:input size="sm" class="font-mono" wire:model="apiTriggers.{{ $action['key'] }}.id_path" :label="__('admin.custom_nodes.trigger_item_id')" placeholder="id" />
                                                </div>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                                <flux:error name="apiTriggers" :deep="false" />
                            </x-tabs.panel>
                        @endif

                        @if ($editingImport)
                            <x-tabs.panel name="file" class="space-y-4" data-test="import-panel-file">
                                <flux:text class="text-xs">{{ __('admin.custom_nodes.update_help') }}</flux:text>
                                <div class="space-y-2">
                                    <flux:input type="file" wire:model="importFile" accept=".json,.yaml,.yml,application/json,application/yaml" :label="__('admin.custom_nodes.updated_file')" data-test="import-file" />
                                    <flux:text wire:loading wire:target="importFile" class="text-xs">{{ __('admin.custom_nodes.reading_file') }}</flux:text>
                                </div>
                            </x-tabs.panel>
                        @endif
                    </x-tabs>

                    <div class="flex justify-end gap-2">
                        <flux:modal.close><flux:button variant="ghost">{{ __('common.cancel') }}</flux:button></flux:modal.close>
                        <flux:button type="submit" variant="primary" data-test="save-import">{{ $editingImport ? __('common.save') : __('admin.custom_nodes.import') }}</flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>
    </x-pages::admin.layout>
</section>
