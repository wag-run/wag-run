<?php

namespace App\Http\Controllers\Prototype;

use App\Engine\Definitions\Field;
use App\Engine\Editor\CanvasMapper;
use App\Engine\Editor\ConnectionRules;
use App\Engine\Graph\GraphNode;
use App\Engine\Graph\WorkflowGraph;
use App\Engine\ImportedApis;
use App\Engine\NodeRegistry;
use App\Enums\NodeKind;
use App\Http\Controllers\Controller;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Services\Workflows;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Prototype: the workflow canvas as an Inertia page on React Flow. Covers
 * the canvas (move, connect, add, delete, rename, undo, redo) and publishing;
 * node settings stay in the Livewire editor. Every change is one request
 * that saves the draft and sends the canvas back, like the Livewire editor's
 * round trips. The undo and redo stacks are the Livewire editor's own session
 * keys, so both editors share one history.
 */
class WorkflowEditorController extends Controller
{
    public const HISTORY_LIMIT = 50;

    public function __construct(
        protected NodeRegistry $registry,
        protected ConnectionRules $rules,
        protected Workflows $workflows,
    ) {}

    public function show(Request $request, Workspace $workspace, Workflow $workflow): Response
    {
        $user = $request->user();

        return Inertia::render('workflows/edit', [
            'title' => $workflow->name.' · '.$workspace->name,
            'workflow' => [
                'id' => $workflow->id,
                'name' => $workflow->name,
                'publishedVersion' => $workflow->publishedVersion?->number,
                'hasUnpublishedChanges' => $workflow->hasUnpublishedChanges(),
                'revision' => $workflow->draft_revision,
                'savedAt' => $workflow->draft_updated_at?->diffForHumans(),
            ],
            'canvas' => fn (): array => $this->canvas($workflow->draft()),
            'palette' => fn (): array => $this->palette($workspace),
            'canEdit' => $user->can('edit-workflows', $workspace),
            'canPublish' => $user->can('publish-workflows', $workspace),
            'canUndo' => session($this->historyKey($workflow, 'undo'), []) !== [],
            'canRedo' => session($this->historyKey($workflow, 'redo'), []) !== [],
            'urls' => [
                'back' => route('workspaces.react.workflows', $workspace),
                'livewire' => route('workspaces.workflows.edit', [$workspace, $workflow]),
                'runs' => route('workspaces.executions', [$workspace, 'workflow' => $workflow->id]),
                'export' => route('workspaces.workflows.export', [$workspace, $workflow]),
                'base' => route('workspaces.react.workflows.edit', [$workspace, $workflow]),
            ],
        ]);
    }

    public function connect(Request $request, Workspace $workspace, Workflow $workflow): RedirectResponse
    {
        $data = $request->validate([
            'source' => ['required', 'string'],
            'sourceHandle' => ['nullable', 'string'],
            'target' => ['required', 'string'],
        ]);

        return $this->change($request, $workflow, function (WorkflowGraph $graph) use ($data): WorkflowGraph|string {
            $port = $data['sourceHandle'] ?: 'main';

            return $this->rules->check($graph, $data['source'], $port, $data['target'])
                ?? $this->rules->connect($graph, $data['source'], $port, $data['target']);
        });
    }

    public function move(Request $request, Workspace $workspace, Workflow $workflow): RedirectResponse
    {
        $data = $request->validate([
            'positions' => ['required', 'array'],
            'positions.*.id' => ['required', 'string'],
            'positions.*.x' => ['required', 'numeric'],
            'positions.*.y' => ['required', 'numeric'],
        ]);

        return $this->change($request, $workflow, function (WorkflowGraph $graph) use ($data): WorkflowGraph {
            foreach ($data['positions'] as $position) {
                if ($graph->has($position['id'])) {
                    $graph = $graph->withNode($this->copy($graph->node($position['id']), position: ['x' => round((float) $position['x']), 'y' => round((float) $position['y'])]));
                }
            }

            return $graph;
        });
    }

    /**
     * Add a node from the palette: dropped, where it landed; clicked, after
     * the selected node and connected to it.
     */
    public function add(Request $request, Workspace $workspace, Workflow $workflow, ImportedApis $apis): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', 'string'],
            'position' => ['nullable', 'array'],
            'after' => ['nullable', 'string'],
        ]);

        abort_unless($this->registry->has($data['type']) && $apis->availableTo($data['type'], $workspace->organization), 404);

        return $this->change($request, $workflow, function (WorkflowGraph $graph) use ($data): WorkflowGraph {
            $definition = $this->registry->make($data['type']);
            $anchor = isset($data['after']) && $graph->has($data['after']) ? $graph->node($data['after']) : null;
            $position = match (true) {
                isset($data['position']) => ['x' => round((float) $data['position']['x']) - 110, 'y' => round((float) $data['position']['y']) - 30],
                $anchor !== null => ['x' => $anchor->position['x'] + 300, 'y' => $anchor->position['y'] + count($graph->outgoing($anchor->id)) * 140],
                default => ['x' => (collect($graph->nodes)->max(fn (GraphNode $node) => $node->position['x']) ?? -220) + 300, 'y' => 160],
            };

            $id = $graph->freeId(str($data['type'])->afterLast('.')->replace('_trigger', '')->toString());
            $config = collect($definition->inputs())->filter(fn (Field $field) => $field->default !== null)->mapWithKeys(fn (Field $field) => [$field->name => $field->default])->all();
            $graph = $graph->withNode(new GraphNode($id, $data['type'], $definition->labelFor($config), $config, position: $position));

            if ($anchor) {
                $port = $this->registry->make($anchor->type)->ports($anchor->config)[0] ?? 'main';

                if ($this->rules->check($graph, $anchor->id, $port, $id) === null) {
                    $graph = $this->rules->connect($graph, $anchor->id, $port, $id);
                }
            }

            Inertia::flash('added', $id);

            return $graph;
        });
    }

    public function remove(Request $request, Workspace $workspace, Workflow $workflow): RedirectResponse
    {
        $data = $request->validate([
            'nodes' => ['array'],
            'nodes.*' => ['string'],
            'edges' => ['array'],
            'edges.*.source' => ['required', 'string'],
            'edges.*.sourceHandle' => ['nullable', 'string'],
            'edges.*.target' => ['required', 'string'],
        ]);

        return $this->change($request, $workflow, function (WorkflowGraph $graph) use ($data): WorkflowGraph {
            foreach ($data['edges'] ?? [] as $edge) {
                $graph = $graph->withoutEdge($edge['source'], $edge['sourceHandle'] ?: 'main', $edge['target']);
            }

            foreach ($data['nodes'] ?? [] as $nodeId) {
                $graph = $graph->withoutNode($nodeId);
            }

            return $graph;
        });
    }

    public function rename(Request $request, Workspace $workspace, Workflow $workflow): RedirectResponse
    {
        $data = $request->validate(['node' => ['required', 'string'], 'name' => ['required', 'string', 'max:255']]);

        return $this->change($request, $workflow, fn (WorkflowGraph $graph): WorkflowGraph => $graph->has($data['node'])
            ? $graph->withNode($this->copy($graph->node($data['node']), name: $data['name']))
            : $graph);
    }

    public function undo(Request $request, Workspace $workspace, Workflow $workflow): RedirectResponse
    {
        return $this->step($request, $workflow, 'undo', 'redo');
    }

    public function redo(Request $request, Workspace $workspace, Workflow $workflow): RedirectResponse
    {
        return $this->step($request, $workflow, 'redo', 'undo');
    }

    public function publish(Request $request, Workspace $workspace, Workflow $workflow): RedirectResponse
    {
        Gate::authorize('publish-workflows', $workspace);

        try {
            $version = $this->workflows->publish($workflow, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors(['publish' => $e->errors()['graph'] ?? array_merge(...array_values($e->errors()))]);
        }

        Inertia::flash('toast', ['text' => __('workflows.edit.published_version_n_new_runs', ['n' => $version->number]), 'variant' => 'success']);

        return back();
    }

    /**
     * Apply one change to the draft and record it for undo. The change
     * returns the new graph, or a reason it can't be made. A change made on
     * a draft someone else has saved since is refused.
     *
     * @param  callable(WorkflowGraph): (WorkflowGraph|string)  $change
     */
    protected function change(Request $request, Workflow $workflow, callable $change, bool $record = true): RedirectResponse
    {
        Gate::authorize('edit-workflows', $workflow->workspace);

        if ((int) $request->input('revision') !== $workflow->draft_revision) {
            Inertia::flash('toast', ['text' => __('workflows.edit.draft_changed_so_not_done'), 'variant' => 'danger']);

            return back();
        }

        $before = $workflow->draft();
        $after = $change($before);

        if (is_string($after)) {
            Inertia::flash('toast', ['text' => $after, 'variant' => 'danger']);

            return back();
        }

        if ($after->toArray() === $before->toArray()) {
            return back();
        }

        if ($record) {
            $this->push($workflow, 'undo', $before->toArray());
            session()->forget($this->historyKey($workflow, 'redo'));
        }

        $this->workflows->saveDraft($workflow, $after, $request->user());

        return back();
    }

    protected function step(Request $request, Workflow $workflow, string $from, string $to): RedirectResponse
    {
        $entries = session($this->historyKey($workflow, $from), []);

        if ($entries === []) {
            return back();
        }

        $current = $workflow->draft()->toArray();

        return $this->change($request, $workflow, function () use ($workflow, $entries, $from, $to, $current): WorkflowGraph {
            $restored = array_pop($entries);
            session()->put($this->historyKey($workflow, $from), $entries);
            $this->push($workflow, $to, $current);

            return WorkflowGraph::fromArray($restored);
        }, record: false);
    }

    /**
     * @param  array<string, mixed>  $graph
     */
    protected function push(Workflow $workflow, string $stack, array $graph): void
    {
        $entries = session($this->historyKey($workflow, $stack), []);
        $entries[] = $graph;

        session()->put($this->historyKey($workflow, $stack), array_slice($entries, -self::HISTORY_LIMIT));
    }

    protected function historyKey(Workflow $workflow, string $stack): string
    {
        return "workflow_editor.{$workflow->id}.{$stack}";
    }

    /**
     * @param  array{x: float|int, y: float|int}|null  $position
     */
    protected function copy(GraphNode $node, ?string $name = null, ?array $position = null): GraphNode
    {
        return new GraphNode($node->id, $node->type, $name ?? $node->name, $node->config, $node->retry, $position ?? $node->position, $node->errorPath, $node->waitForAll, $node->masking);
    }

    /**
     * The canvas as CanvasMapper draws it for WireFlow: React Flow reads the
     * same node and edge shape, so the mapper is reused as it is.
     *
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    protected function canvas(WorkflowGraph $graph): array
    {
        $canvas = app(CanvasMapper::class)->toCanvas($graph);
        $canvas['nodes'] = array_map(function (array $node): array {
            $node['type'] = ($node['data']['isNote'] ?? false) ? 'note' : 'wag';
            $node['data']['iconHtml'] = $this->icon($node['data']['icon']);

            return $node;
        }, $canvas['nodes']);

        return $canvas;
    }

    /**
     * Every node a person can add, grouped by its palette folder.
     *
     * @return list<array{type: string, label: string, description: string, iconHtml: string, group: string, isTrigger: bool}>
     */
    protected function palette(Workspace $workspace): array
    {
        $nodes = [...$this->registry->all(), ...app(ImportedApis::class)->nodesFor($workspace->organization)];
        $items = [];

        foreach ($nodes as $type => $node) {
            if ($node->kind() === NodeKind::Note) {
                continue;
            }

            $items[] = [
                'type' => $type,
                'label' => $node->label(),
                'description' => $node->description(),
                'iconHtml' => $this->icon($node->icon()),
                'group' => implode(' › ', $node->paletteGroup()),
                'isTrigger' => $node->kind() === NodeKind::Trigger,
            ];
        }

        usort($items, fn (array $a, array $b): int => [$b['isTrigger'], $a['group'], $a['label']] <=> [$a['isTrigger'], $b['group'], $b['label']]);

        return $items;
    }

    protected function icon(string $name): string
    {
        return Blade::render('<flux:icon :icon="$icon" variant="mini" class="size-4" />', ['icon' => $name]);
    }
}
