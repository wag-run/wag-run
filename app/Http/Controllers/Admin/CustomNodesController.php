<?php

namespace App\Http\Controllers\Admin;

use App\Engine\ImportedApis;
use App\Models\ApiAction;
use App\Models\ApiImport;
use App\Models\Organization;
use App\Models\Workflow;
use App\Support\Audit;
use App\Support\OpenApi\OpenApiReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Org settings › Custom nodes: the organization's imported APIs, each of
 * whose actions can be offered as a node and whose list actions as a
 * trigger. The import dialog reads a file as JSON, so the dialog keeps what
 * is chosen in it; the file waits in the cache until it is imported.
 */
class CustomNodesController extends AdminController
{
    /**
     * How many of an imported API's nodes the table names before the rest
     * go behind "and N more".
     */
    public const ADDS_SHOWN = 5;

    public function index(ImportedApis $apis): Response
    {
        $organization = Organization::current();
        $usage = $apis->workflowsUsing($organization);

        $imports = $organization->apiImports()->with(['actions' => fn ($query) => $query->orderBy('id')])->orderBy('name')->get()
            ->map(function (ApiImport $import) use ($usage): array {
                $triggers = $import->actions->filter(fn (ApiAction $action) => $action->trigger_enabled && $action->canBeTrigger());
                $offered = [
                    ...$triggers->map(fn (ApiAction $action) => __('imports.trigger.label', ['action' => $action->label]))->values()->all(),
                    ...$import->actions->where('enabled', true)->pluck('label')->values()->all(),
                ];

                return [
                    'id' => $import->id,
                    'name' => $import->name,
                    'baseUrl' => $import->base_url,
                    'shown' => array_slice($offered, 0, self::ADDS_SHOWN),
                    'more' => array_slice($offered, self::ADDS_SHOWN),
                    'total' => $import->actions->count(),
                    'actions' => $import->actions->where('enabled', true)->count(),
                    'triggers' => $triggers->count(),
                    'workflows' => array_map(fn (Workflow $workflow): array => [
                        'id' => $workflow->id,
                        'name' => $workflow->name,
                        'url' => route('workspaces.workflows.edit', [$workflow->workspace, $workflow]),
                    ], $usage[$import->id] ?? []),
                    'edit' => [
                        'apiName' => $import->name,
                        'apiBaseUrl' => $import->base_url,
                        'apiActions' => $import->actions->where('enabled', true)->pluck('key')->values()->all(),
                        'apiTriggers' => (object) $import->actions->where('method', 'GET')
                            ->mapWithKeys(fn (ApiAction $action) => [$action->key => $this->triggerChoice($action->trigger, offered: $action->trigger_enabled)])
                            ->all(),
                        'preview' => [
                            'name' => $import->name,
                            'auth' => $this->authLabel($import->auth['credential_type'] ?? null),
                            'warnings' => [],
                            'actions' => $import->actions->map(fn (ApiAction $action) => [...$action->only(['key', 'method', 'path', 'label']), 'status' => $action->removed_upstream ? 'removed' : ''])->values()->all(),
                        ],
                    ],
                    'updateUrl' => route('admin.custom-nodes.update', $import->id),
                    'deleteUrl' => route('admin.custom-nodes.destroy', $import->id),
                ];
            })->values();

        return $this->render('admin/custom-nodes', __('admin.custom_nodes.title'), [
            'imports' => $imports,
            'urls' => [
                'read' => route('admin.custom-nodes.read'),
                'store' => route('admin.custom-nodes.store'),
            ],
        ]);
    }

    /**
     * Read a chosen file and say what it holds, to choose from before
     * importing. For an import being edited, it shows what the newer file
     * changes, keeping what is checked in the dialog.
     */
    public function read(Request $request, OpenApiReader $reader): JsonResponse
    {
        $this->authorizeAdmin();

        $request->validate(['importFile' => ['required', 'file', 'max:'.(OpenApiReader::MAX_BYTES / 1024)]]);

        try {
            $document = (string) file_get_contents($request->file('importFile')->getRealPath());
            $api = $reader->read($document);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['importFile' => $e->getMessage()]);
        }

        $editing = $request->filled('editingImport')
            ? Organization::current()->apiImports()->with(['actions' => fn ($query) => $query->orderBy('id')])->findOrFail((int) $request->input('editingImport'))
            : null;

        $importKey = (string) Str::uuid();
        Cache::put("api-import:{$importKey}", $document, now()->addMinutes(30));

        if ($editing !== null) {
            return response()->json(['importKey' => $importKey, ...$this->previewNewerFile($editing, $api, $request)]);
        }

        $triggers = [];

        foreach ($api['actions'] as $action) {
            if ($action['method'] === 'GET') {
                $triggers[$action['key']] = $this->triggerChoice($action['trigger'], offered: trim($action['trigger']['id_path'] ?? '') !== '');
            }
        }

        return response()->json([
            'importKey' => $importKey,
            'preview' => [
                'name' => $api['name'],
                'auth' => $this->authLabel($api['auth']['credential_type'] ?? null),
                'warnings' => $api['warnings'],
                'actions' => array_map(fn (array $action) => array_intersect_key($action, array_flip(['key', 'method', 'path', 'label'])), $api['actions']),
            ],
            'apiName' => $api['name'],
            'apiBaseUrl' => $api['base_url'],
            'apiActions' => array_column($api['actions'], 'key'),
            'apiTriggers' => (object) $triggers,
        ]);
    }

    public function store(Request $request, ImportedApis $apis, OpenApiReader $reader): RedirectResponse
    {
        $this->authorizeAdmin();

        $document = $this->cachedDocument($request);

        if ($document === null) {
            throw ValidationException::withMessages(['importFile' => __('admin.custom_nodes.read_the_file_again')]);
        }

        $actions = $reader->read($document)['actions'];
        [$apiActions, $triggers] = $this->validateApi($request, $actions);

        $import = $apis->import(Organization::current(), $document, $request->input('apiName'), $request->input('apiBaseUrl'), $apiActions, $triggers)['import'];
        Cache::forget('api-import:'.$request->input('importKey'));
        Audit::record('api_import.imported', $import, metadata: ['actions' => count($apiActions), 'triggers' => count($triggers)], label: $import->name);

        Inertia::flash('toast', ['text' => __('admin.custom_nodes.api_imported', ['name' => $import->name]), 'variant' => 'success']);

        return back();
    }

    public function update(Request $request, ImportedApis $apis, OpenApiReader $reader, int $import): RedirectResponse
    {
        $this->authorizeAdmin();

        $import = Organization::current()->apiImports()->with(['actions' => fn ($query) => $query->orderBy('id')])->findOrFail($import);
        $document = null;
        $actions = $import->actions->map(fn (ApiAction $action) => $action->only(['key', 'method']))->all();

        if ($request->filled('importKey')) {
            $document = $this->cachedDocument($request);

            if ($document === null) {
                throw ValidationException::withMessages(['importFile' => __('admin.custom_nodes.read_the_file_again')]);
            }

            $actions = [...$actions, ...$reader->read($document)['actions']];
        }

        [$apiActions, $triggers] = $this->validateApi($request, $actions);
        $changes = $document !== null ? $apis->reimport($import, $document) : null;

        if ($document !== null) {
            Cache::forget('api-import:'.$request->input('importKey'));
        }

        $import->update(['name' => $request->input('apiName'), 'base_url' => rtrim((string) $request->input('apiBaseUrl'), '/')]);
        $import->actions()->update(['enabled' => false]);
        $import->actions()->whereIn('key', $apiActions)->update(['enabled' => true]);
        $apis->offerTriggers($import, $triggers);
        Audit::record('api_import.updated', $import, metadata: [
            'actions' => count($apiActions),
            'triggers' => count($triggers),
            ...($changes ? ['from_newer_file' => true, 'added' => $changes['added'], 'removed' => $changes['removed']] : []),
        ], label: $import->name);

        Inertia::flash('toast', ['text' => __('admin.custom_nodes.api_updated', ['name' => $import->name]), 'variant' => 'success']);

        return back();
    }

    public function destroy(int $import): RedirectResponse
    {
        $this->authorizeAdmin();

        $import = Organization::current()->apiImports()->findOrFail($import);
        Audit::record('api_import.deleted', $import, label: $import->name);
        $import->delete();

        Inertia::flash('toast', ['text' => __('admin.custom_nodes.api_deleted', ['name' => $import->name])]);

        return back();
    }

    /**
     * What a newer file changes: actions still in it take their new
     * definition and keep whether they are checked in the dialog, new ones
     * are added unchecked, and ones it no longer has are kept and marked.
     *
     * @param  array{auth: array<string, mixed>|null, warnings: list<string>, actions: list<array{key: string, method: string, path: string, label: string, trigger: array<string, mixed>|null}>}  $api
     * @return array<string, mixed>
     */
    protected function previewNewerFile(ApiImport $import, array $api, Request $request): array
    {
        $chosenActions = array_map('strval', (array) $request->input('apiActions', []));
        $chosenTriggers = $this->submittedTriggers($request);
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
                $chosen = $existing->has($action['key']) ? ($chosenTriggers[$action['key']] ?? null) : null;
                $triggers[$action['key']] = $chosen !== null && trim($chosen['id_path']) !== ''
                    ? $chosen
                    : $this->triggerChoice($action['trigger'], offered: (bool) ($chosen['offered'] ?? false));
            }
        }

        // Eloquent's except() goes by model ID, so filter by action key here.
        foreach ($import->actions->reject(fn (ApiAction $action) => in_array($action->key, $inFile, true)) as $action) {
            $actions[] = [...$action->only(['key', 'method', 'path', 'label']), 'status' => 'removed'];

            if ($action->method === 'GET') {
                $triggers[$action->key] = $chosenTriggers[$action->key] ?? $this->triggerChoice($action->trigger, offered: $action->trigger_enabled);
            }
        }

        return [
            'preview' => [
                'name' => $import->name,
                'auth' => $this->authLabel($api['auth']['credential_type'] ?? null),
                'warnings' => $api['warnings'],
                'actions' => $actions,
            ],
            'apiActions' => array_values(array_intersect(array_column($actions, 'key'), $chosenActions)),
            'apiTriggers' => (object) $triggers,
        ];
    }

    /**
     * Validate the dialog against the actions it offered, and give the keys
     * of the actions to offer as nodes and the triggers to offer, by key.
     *
     * @param  array<int, array{key: string, method: string}>  $offered
     * @return array{list<string>, array<string, array{list_path: string, id_path: string}>}
     */
    protected function validateApi(Request $request, array $offered): array
    {
        $request->validate([
            'apiName' => ['required', 'string', 'max:200'],
            'apiBaseUrl' => ['required', 'url:http,https', 'max:2048'],
            'apiActions' => ['array'],
            'apiActions.*' => ['string', Rule::in(array_column($offered, 'key'))],
            'apiTriggers' => ['array'],
            'apiTriggers.*.offered' => ['boolean'],
            'apiTriggers.*.list_path' => ['nullable', 'string', 'max:200'],
            'apiTriggers.*.id_path' => ['nullable', 'string', 'max:200', 'required_if_accepted:apiTriggers.*.offered'],
        ], ['apiTriggers.*.id_path.required_if_accepted' => __('admin.custom_nodes.trigger_needs_item_id')], ['apiTriggers.*.id_path' => __('admin.custom_nodes.trigger_item_id'), 'apiTriggers.*.list_path' => __('admin.custom_nodes.trigger_list')]);

        $triggers = $this->submittedTriggers($request);
        $getActions = array_column(array_filter($offered, fn (array $action) => $action['method'] === 'GET'), 'key');

        if (array_diff(array_keys($triggers), $getActions) !== []) {
            throw ValidationException::withMessages(['apiTriggers' => __('admin.custom_nodes.only_get_triggers')]);
        }

        return [
            array_values(array_map('strval', (array) $request->input('apiActions', []))),
            collect($triggers)
                ->filter(fn (array $trigger) => $trigger['offered'])
                ->map(fn (array $trigger) => ['list_path' => trim($trigger['list_path']), 'id_path' => trim($trigger['id_path'])])
                ->all(),
        ];
    }

    /**
     * The triggers as the dialog sent them, by action key.
     *
     * @return array<string, array{offered: bool, list_path: string, id_path: string}>
     */
    protected function submittedTriggers(Request $request): array
    {
        return collect((array) $request->input('apiTriggers', []))
            ->filter(fn ($trigger) => is_array($trigger))
            ->map(fn (array $trigger) => [
                'offered' => filter_var($trigger['offered'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'list_path' => (string) ($trigger['list_path'] ?? ''),
                'id_path' => (string) ($trigger['id_path'] ?? ''),
            ])
            ->all();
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

    protected function cachedDocument(Request $request): ?string
    {
        $document = Str::isUuid((string) $request->input('importKey')) ? Cache::get('api-import:'.$request->input('importKey')) : null;

        return is_string($document) ? $document : null;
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
}
