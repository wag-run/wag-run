<?php

namespace App\Http\Controllers\Workflows;

use App\Engine\Definitions\Field;
use App\Engine\Editor\DataPicker;
use App\Engine\Editor\ExpressionPreview;
use App\Engine\Engine;
use App\Engine\Graph\GraphNode;
use App\Engine\Graph\GraphVariable;
use App\Engine\Graph\StoreReferenceValidator;
use App\Engine\Graph\VariableValidator;
use App\Engine\ImportedApis;
use App\Engine\NodeRegistry;
use App\Engine\Nodes\Triggers\ManualTrigger;
use App\Engine\Nodes\Triggers\McpServerTrigger;
use App\Engine\RunVariables;
use App\Engine\Templates\HelperFunctions;
use App\Enums\ConcurrencyPolicy;
use App\Enums\NodeKind;
use App\Enums\ValueType;
use App\Models\Workflow;
use App\Models\WorkflowVersion;
use App\Models\Workspace;
use App\Services\ManualRuns;
use App\Services\WorkflowInstalls;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The workflow editor page: the palette, the canvas, and the settings panel
 * for the workflow or the selected node (?node=). Changes go to the other
 * controllers in this folder, which redirect back here.
 */
class WorkflowEditorController extends EditorController
{
    public function show(Request $request, Workspace $workspace, Workflow $workflow): Response|RedirectResponse
    {
        $user = $request->user();
        $nodeId = $request->query('node');

        if ($this->arrivingFresh($request)) {
            $this->arrive($workflow);

            // Back from connecting an account on a node: open that node again.
            if ($nodeId === null && is_string($selectNode = session('editor_select_node'))) {
                session()->reflash();

                return redirect()->route('workspaces.workflows.edit', [$workspace, $workflow, 'node' => $selectNode]);
            }
        }

        if (is_string($nodeId) && $workflow->draft()->has($nodeId)) {
            if (($this->panel($workflow)['node'] ?? null) !== $nodeId) {
                $this->selectNode($workflow, $nodeId);
            }
        } else {
            $this->deselect($workflow);
        }

        $panel = $this->panel($workflow);
        $canEdit = $user->can('edit-workflows', $workspace);
        $canRun = $user->can('run-workflows', $workspace);
        $routeTo = fn (string $name, array $parameters = []): string => route("workspaces.workflows.edit.{$name}", [$workspace, $workflow, ...$parameters]);

        return Inertia::render('workflows/edit', [
            'title' => $workflow->name.' · '.$workspace->name,
            'workflow' => fn (): array => [
                'id' => $workflow->id,
                'name' => $workflow->name,
                'publishedVersion' => $workflow->publishedVersion?->number,
                'hasUnpublishedChanges' => $workflow->hasUnpublishedChanges(),
                'revision' => $workflow->draft_revision,
                'savedLabel' => match (true) {
                    $workflow->draft_updated_at === null => '',
                    $workflow->draftUpdatedBy && ! $workflow->draftUpdatedBy->is($user) => __('workflows.edit.draft_saved_time_by_name', ['time' => $workflow->draft_updated_at->diffForHumans(), 'name' => $workflow->draftUpdatedBy->name]),
                    default => __('workflows.edit.draft_saved_time', ['time' => $workflow->draft_updated_at->diffForHumans()]),
                },
                'draftChangedLabel' => $this->draftChangedLabel($workflow),
            ],
            'workspaceName' => $workspace->name,
            'pendingInstall' => fn (): bool => app(WorkflowInstalls::class)->isPending($workflow),
            'connectionResult' => session()->has('oauth_error')
                ? ['variant' => 'danger', 'text' => (string) session('oauth_error')]
                : (session()->has('oauth_status') ? ['variant' => 'success', 'text' => (string) session('oauth_status')] : null),
            'can' => [
                'edit' => $canEdit,
                'run' => $workflow->publishedVersion !== null && $canRun,
                'test' => $canEdit && $canRun,
                'publish' => $user->can('publish-workflows', $workspace),
            ],
            'history' => fn (): array => [
                'canUndo' => $this->hasHistory($workflow, 'undo'),
                'canRedo' => $this->hasHistory($workflow, 'redo'),
                'hasClipboard' => session()->has(self::CLIPBOARD_KEY),
            ],
            'canvas' => fn (): array => $this->canvas($workflow->draft()),
            'palette' => fn (): array => $canEdit ? $this->palette($workspace) : [],
            'functions' => fn (): array => HelperFunctions::catalog(),
            'selected' => $panel['node'] ?? null,
            'inspector' => fn (): ?array => $panel ? (new InspectorProps($workflow, $workspace))->for($panel) : null,
            'settings' => fn (): array => $this->settings($workflow, $workspace),
            'variables' => fn (): array => $this->variables($workflow, $workspace),
            'run' => fn (): array => $this->runProps($workflow),
            'versions' => fn (): array => $workflow->versions()->with('creator')->orderByDesc('number')->get()
                ->map(fn (WorkflowVersion $version): array => [
                    'id' => $version->id,
                    'number' => $version->number,
                    'live' => $version->id === $workflow->published_version_id,
                    'meta' => collect([$version->creator->name ?? __('workflows.edit.unknown'), $version->created_at->diffForHumans(), $version->note ?: null])->filter()->join(' · '),
                    'rollbackUrl' => $routeTo('rollback', ['version' => $version->id]),
                ])->all(),
            'urls' => [
                'self' => route('workspaces.workflows.edit', [$workspace, $workflow]),
                'back' => route('workspaces.workflows', $workspace),
                'runs' => route('workspaces.executions', [$workspace, 'workflow' => $workflow->id]),
                'export' => route('workspaces.workflows.export', [$workspace, $workflow]),
                'base' => route('workspaces.workflows.edit', [$workspace, $workflow]),
            ],
        ]);
    }

    /**
     * Tell the others which node's settings this person has open, when
     * someone joins the workflow's channel.
     */
    public function focus(Workspace $workspace, Workflow $workflow): HttpResponse
    {
        if ($panel = $this->panel($workflow)) {
            $this->announceFocus($workflow, $panel['node']);
        }

        return response()->noContent();
    }

    /**
     * Show the saved draft, after someone else changed it.
     */
    public function reload(Workspace $workspace, Workflow $workflow): RedirectResponse
    {
        $this->reloadDraft($workflow);

        return $this->backToEditor($workspace, $workflow);
    }

    /**
     * Catch up with a draft that someone else changed, when the editor hears
     * of it over the socket.
     */
    public function sync(Workspace $workspace, Workflow $workflow): RedirectResponse
    {
        if ($this->draftIsBehind($workflow)) {
            $this->reloadDraft($workflow);
        }

        return $this->backToEditor($workspace, $workflow);
    }

    /**
     * What a templated field of a node would become, worked out with the
     * data of the workflow's latest run, for the field's preview. A field
     * the node checks once for each item of a list is worked out for the
     * list's first item.
     */
    public function preview(Request $request, Workspace $workspace, Workflow $workflow): JsonResponse
    {
        $data = $request->validate(['node' => ['required', 'string'], 'text' => ['nullable', 'string'], 'each' => ['boolean']]);
        $template = (string) ($data['text'] ?? '');
        $graph = $workflow->draft();

        if (! $graph->has($data['node']) || ! str_contains($template, '{{') || mb_strlen($template) > 20000) {
            return $this->previewResponse(null);
        }

        if (! ($data['each'] ?? false)) {
            return $this->previewResponse(app(ExpressionPreview::class)->preview($workflow, $data['node'], $template));
        }

        $node = $graph->node($data['node']);
        $field = collect($this->definitionOf($node)?->inputs() ?? [])->first(fn (Field $field) => $field->eachItemOf !== null);

        return $this->previewResponse($field
            ? app(ExpressionPreview::class)->previewForEachItem($workflow, $node->id, (string) ($node->config[$field->eachItemOf] ?? ''), $template)
            : null);
    }

    /**
     * What a variable's starting value would start a run as, worked out
     * with the latest run's trigger input and the data store as it is now.
     */
    public function previewStartingValue(Request $request, Workspace $workspace, Workflow $workflow): JsonResponse
    {
        $data = $request->validate(['name' => ['nullable', 'string'], 'type' => ['nullable', 'string'], 'text' => ['nullable', 'string']]);
        $template = (string) ($data['text'] ?? '');

        if (! str_contains($template, '{{') || mb_strlen($template) > RunVariables::STARTING_VALUE_MAX_LENGTH) {
            return $this->previewResponse(null);
        }

        return $this->previewResponse(app(ExpressionPreview::class)->previewStartingValue($workflow, new GraphVariable((string) ($data['name'] ?? ''), (string) ($data['type'] ?? 'string'), $template)));
    }

    /**
     * A preview as JSON, or JSON null when there is none to show: a plain
     * response()->json(null) would send an empty object.
     *
     * @param  array<string, mixed>|null  $preview
     */
    protected function previewResponse(?array $preview): JsonResponse
    {
        return $preview === null ? new JsonResponse('null', json: true) : response()->json($preview);
    }

    /**
     * Whether this request brings someone to the editor, rather than
     * reloading it after a change: a page load from elsewhere, not a
     * reload of this page or a redirect back to it.
     */
    protected function arrivingFresh(Request $request): bool
    {
        if ($request->header('X-Inertia-Partial-Component') === 'workflows/edit') {
            return false;
        }

        $referer = $request->headers->get('referer');

        return ! $referer || rtrim((string) parse_url($referer, PHP_URL_PATH), '/') !== rtrim('/'.$request->path(), '/');
    }

    /**
     * The palette's folders, keyed by their path joined with " › " ('' for
     * the top level), with groups of triggers first. Each lists the groups
     * nested in it, with how many nodes each holds, and the nodes directly
     * in it. Sticky notes are left out: they are added from the canvas's
     * context menu.
     *
     * @return list<array{key: string, name: string, groups: list<array{key: string, name: string, icon: string, count: int}>, items: list<array{type: string, label: string, description: string, icon: string}>}>
     */
    protected function palette(Workspace $workspace): array
    {
        $entries = ['triggers' => [], 'actions' => []];
        $nodes = [...app(NodeRegistry::class)->all(), ...app(ImportedApis::class)->nodesFor($workspace->organization)];

        foreach ($nodes as $type => $node) {
            if ($node->kind() === NodeKind::Note) {
                continue;
            }

            $entries[$node->kind() === NodeKind::Trigger ? 'triggers' : 'actions'][] = [
                $node->paletteGroup(),
                ['type' => $type, 'label' => $node->label(), 'description' => $node->description(), 'icon' => $node->icon()],
            ];
        }

        $folders = ['' => ''];
        $groups = [];
        $items = [];

        foreach ([...$entries['triggers'], ...$entries['actions']] as [$path, $item]) {
            $parent = '';

            foreach ($path as $depth => $name) {
                $key = implode(' › ', array_slice($path, 0, $depth + 1));
                $folders[$key] ??= $name;
                $groups[$parent][$key] ??= ['key' => $key, 'name' => $name, 'icon' => $item['icon'], 'count' => 0];
                $groups[$parent][$key]['count']++;
                $parent = $key;
            }

            $items[$parent][] = $item;
        }

        return array_map(fn (string $key, string $name): array => [
            'key' => $key,
            'name' => $name,
            'groups' => array_values($groups[$key] ?? []),
            'items' => $items[$key] ?? [],
        ], array_keys($folders), $folders);
    }

    /**
     * The workflow settings form, as saved.
     *
     * @return array<string, mixed>
     */
    protected function settings(Workflow $workflow, Workspace $workspace): array
    {
        return [
            'values' => [
                'name' => $workflow->name,
                'description' => (string) $workflow->description,
                'concurrency' => $workflow->concurrency->value,
                'enabled' => $workflow->is_enabled,
                'customRetention' => $workflow->retention_days !== null,
                'retentionDays' => $workflow->retention_days ?? $workspace->effectiveRetentionDays(),
                'customRunLimit' => $workflow->max_runs_per_minute !== null,
                'maxRunsPerMinute' => $workflow->max_runs_per_minute ?? $workspace->organization->max_runs_per_minute ?? Engine::DEFAULT_MAX_RUNS_PER_MINUTE,
            ],
            'concurrencyOptions' => array_map(fn (ConcurrencyPolicy $policy): array => [$policy->value, $policy->label()], ConcurrencyPolicy::cases()),
        ];
    }

    /**
     * The workflow's variables, what is wrong with them, and what their
     * starting values can reference.
     *
     * @return array<string, mixed>
     */
    protected function variables(Workflow $workflow, Workspace $workspace): array
    {
        $graph = $workflow->draft();
        $problems = [];

        foreach (array_merge_recursive(app(VariableValidator::class)->declarationProblems($graph), app(StoreReferenceValidator::class)->declarationProblems($graph, $workspace)) as $name => $messages) {
            foreach ($messages as $message) {
                $problems[] = $name === '' || is_int($name) ? $message : __('workflows.editor.variable_name_problem', ['name' => $name, 'problem' => $message]);
            }
        }

        return [
            'list' => array_values(array_map(fn (GraphVariable $variable): array => [
                'name' => $variable->name,
                'type' => $variable->type,
                'typeLabel' => $variable->valueType()?->label() ?? $variable->type,
                'value' => $variable->value,
                'short' => Str::limit($variable->value, 80),
                'title' => Str::limit($variable->value, 500),
            ], $graph->variables)),
            'problems' => $problems,
            'types' => array_map(fn (ValueType $type): array => [$type->value, $type->label()], ValueType::cases()),
            'picker' => app(DataPicker::class)->optionsForStartingValue($graph, $workspace),
        ];
    }

    /**
     * What a run and a test run ask for first.
     *
     * @return array<string, mixed>
     */
    protected function runProps(Workflow $workflow): array
    {
        $runs = app(ManualRuns::class);
        $trigger = $runs->testTrigger($workflow);
        $testTrigger = $trigger && $trigger->type !== ManualTrigger::type() ? $trigger : null;

        return [
            'fields' => $workflow->publishedVersion ? $runs->fields($workflow) : [],
            'testFields' => $runs->fields($workflow, $workflow->draft()),
            'testTriggerName' => $testTrigger?->name,
            'samplePayload' => $testTrigger ? $this->samplePayload($testTrigger) : '',
        ];
    }

    /**
     * A starting point for a test run's sample data, shaped like what the
     * trigger normally receives.
     */
    protected function samplePayload(GraphNode $trigger): string
    {
        $sample = match ($trigger->type) {
            'core.webhook_trigger' => ['method' => 'POST', 'headers' => (object) [], 'query' => (object) [], 'body' => (object) []],
            'core.mcp_server_trigger' => ['kind' => 'tool', 'name' => (string) (McpServerTrigger::tools($trigger->config)[1]['name'] ?? ''), 'arguments' => (object) []],
            'core.form_trigger' => ['values' => (object) collect((array) ($trigger->config['fields'] ?? []))->filter(fn ($field) => is_array($field) && filled($field['name'] ?? null))->mapWithKeys(fn ($field) => [$field['name'] => ''])->all()],
            'core.schedule_trigger' => ['scheduled_at' => now()->toIso8601String()],
            default => (object) [],
        };

        return (string) json_encode($sample, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }
}
