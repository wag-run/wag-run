<?php

namespace App\Http\Controllers\Workflows;

use App\Engine\Definitions\Field;
use App\Engine\Editor\ConnectionRules;
use App\Engine\Graph\GraphNode;
use App\Engine\Graph\WorkflowGraph;
use App\Engine\ImportedApis;
use App\Engine\NodeRegistry;
use App\Models\Workflow;
use App\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Changes made on the workflow editor's canvas: connecting, moving, adding,
 * removing, copying and pasting nodes, and stepping through the history.
 * Each saves the draft and goes back to the editor.
 */
class CanvasController extends EditorController
{
    public function __construct(protected ConnectionRules $rules) {}

    /**
     * Connect an output of one node to another node. A connection the rules
     * don't allow is refused with the reason.
     */
    public function connect(Request $request, Workspace $workspace, Workflow $workflow): RedirectResponse
    {
        Gate::authorize('edit-workflows', $workspace);

        $data = $request->validate([
            'source' => ['required', 'string'],
            'sourceHandle' => ['nullable', 'string'],
            'target' => ['required', 'string'],
        ]);

        $graph = $workflow->draft();
        $port = $data['sourceHandle'] ?: 'main';

        if ($reason = $this->rules->check($graph, $data['source'], $port, $data['target'])) {
            Inertia::flash('toast', ['text' => $reason, 'variant' => 'danger']);

            return $this->backToEditor($workspace, $workflow);
        }

        $this->save($workflow, $this->rules->connect($graph, $data['source'], $port, $data['target']));

        return $this->backToEditor($workspace, $workflow);
    }

    /**
     * Save where nodes now sit, as one change to undo: several dragged
     * together, moved with the arrow keys, aligned, or spread out. Nodes
     * that have not moved are left alone.
     */
    public function move(Request $request, Workspace $workspace, Workflow $workflow): RedirectResponse
    {
        $data = $request->validate([
            'positions' => ['required', 'array'],
            'positions.*.id' => ['required', 'string'],
            'positions.*.x' => ['required', 'numeric'],
            'positions.*.y' => ['required', 'numeric'],
        ]);

        if (! $request->user()->can('edit-workflows', $workspace)) {
            return $this->backToEditor($workspace, $workflow);
        }

        $graph = $workflow->draft();
        $moved = false;

        foreach ($data['positions'] as $position) {
            if (! $graph->has($position['id'])) {
                continue;
            }

            $node = $graph->node($position['id']);
            $to = ['x' => round((float) $position['x']), 'y' => round((float) $position['y'])];

            if ($to['x'] == $node->position['x'] && $to['y'] == $node->position['y']) {
                continue;
            }

            $graph = $graph->withNode(new GraphNode($node->id, $node->type, $node->name, $node->config, $node->retry, $to, $node->errorPath, $node->waitForAll, $node->masking));
            $moved = true;
        }

        if ($moved) {
            $this->save($workflow, $graph);
        }

        return $this->backToEditor($workspace, $workflow);
    }

    /**
     * Add a node from the palette. Clicked, it goes after the selected node
     * and connects to it; dropped on the canvas, it goes where it was
     * dropped, unconnected. The new node is selected.
     */
    public function add(Request $request, Workspace $workspace, Workflow $workflow, NodeRegistry $registry, ImportedApis $apis): RedirectResponse
    {
        Gate::authorize('edit-workflows', $workspace);

        $data = $request->validate([
            'type' => ['required', 'string'],
            'position' => ['nullable', 'array'],
            'position.x' => ['numeric'],
            'position.y' => ['numeric'],
            'after' => ['nullable', 'string'],
        ]);

        abort_unless($registry->has($data['type']) && $apis->availableTo($data['type'], $workspace->organization), 404);

        $definition = $registry->make($data['type']);
        $graph = $workflow->draft();
        $droppedAt = $data['position'] ?? null;
        $anchor = $droppedAt === null && isset($data['after']) && $graph->has($data['after']) ? $graph->node($data['after']) : null;
        $siblings = $anchor ? count($graph->outgoing($anchor->id)) : 0;
        $position = match (true) {
            $droppedAt !== null => ['x' => round((float) ($droppedAt['x'] ?? 0)) - 110, 'y' => round((float) ($droppedAt['y'] ?? 0)) - 30],
            $anchor !== null => ['x' => $anchor->position['x'] + 300, 'y' => $anchor->position['y'] + ($siblings * 140)],
            default => ['x' => (collect($graph->nodes)->max(fn ($node) => $node->position['x']) ?? -220) + 300, 'y' => 160],
        };

        $id = $graph->freeId(str($data['type'])->afterLast('.')->replace('_trigger', '')->toString());
        $config = collect($definition->inputs())->filter(fn (Field $field) => $field->default !== null)->mapWithKeys(fn (Field $field) => [$field->name => $field->default])->all();
        $graph = $graph->withNode(new GraphNode($id, $data['type'], $definition->labelFor($config), $config, position: $position));

        $port = $anchor ? $this->firstPort($graph, $anchor) : null;

        if ($anchor && $port && $this->rules->check($graph, $anchor->id, $port, $id) === null) {
            $graph = $this->rules->connect($graph, $anchor->id, $port, $id);
        }

        if (! $this->save($workflow, $graph)) {
            return $this->backToEditor($workspace, $workflow);
        }

        $this->selectNode($workflow, $id);
        Inertia::flash('added', ['id' => $id, 'center' => $droppedAt === null ? ['x' => $position['x'] + 110, 'y' => $position['y'] + 40] : null]);

        return $this->backToEditor($workspace, $workflow, $id);
    }

    /**
     * Remove nodes, with their connections, and connections, as one change.
     */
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

        if (! $request->user()->can('edit-workflows', $workspace)) {
            return $this->backToEditor($workspace, $workflow);
        }

        $graph = $workflow->draft();
        $selected = $this->panel($workflow)['node'] ?? null;

        foreach ($data['edges'] ?? [] as $edge) {
            $graph = $graph->withoutEdge($edge['source'], ($edge['sourceHandle'] ?? null) ?: 'main', $edge['target']);
        }

        foreach ($data['nodes'] ?? [] as $nodeId) {
            $graph = $graph->withoutNode($nodeId);
        }

        if ($graph->toArray() !== $workflow->draft()->toArray()) {
            $this->save($workflow, $graph);
        }

        if ($selected !== null && in_array($selected, $data['nodes'] ?? [], true)) {
            $this->deselect($workflow);

            return $this->backToEditor($workspace, $workflow);
        }

        return $this->backToEditor($workspace, $workflow);
    }

    /**
     * Put nodes, and the connections between them, on the session clipboard.
     */
    public function copy(Request $request, Workspace $workspace, Workflow $workflow): RedirectResponse
    {
        $this->copyNodes($workflow, $this->nodeIds($request));

        return $this->backToEditor($workspace, $workflow);
    }

    public function cut(Request $request, Workspace $workspace, Workflow $workflow): RedirectResponse
    {
        Gate::authorize('edit-workflows', $workspace);

        $ids = $this->nodeIds($request);
        $this->copyNodes($workflow, $ids, 'workflows.edit.cut_n_nodes');

        $graph = $workflow->draft();

        foreach ($ids as $id) {
            $graph = $graph->withoutNode($id);
        }

        if (in_array($this->panel($workflow)['node'] ?? null, $ids, true)) {
            $this->deselect($workflow);
        }

        $this->save($workflow, $graph);

        return $this->backToEditor($workspace, $workflow);
    }

    /**
     * Add copies of the clipboard's nodes with new ids. At a position (a
     * right-click on the canvas), the copies start there; otherwise they
     * sit a little below and right of the last paste.
     */
    public function paste(Request $request, Workspace $workspace, Workflow $workflow): RedirectResponse
    {
        Gate::authorize('edit-workflows', $workspace);

        $data = $request->validate(['at' => ['nullable', 'array'], 'at.x' => ['numeric'], 'at.y' => ['numeric']]);
        $clipboard = session(self::CLIPBOARD_KEY);
        $nodes = is_array($clipboard) ? array_values(array_map(fn (array $node) => GraphNode::fromArray($node), $clipboard['nodes'] ?? [])) : [];

        if ($nodes === []) {
            return $this->backToEditor($workspace, $workflow);
        }

        $at = $data['at'] ?? null;
        $pasted = (int) ($clipboard['pasted'] ?? 0) + 1;
        [$dx, $dy] = $at !== null
            ? [round((float) ($at['x'] ?? 0)) - min(array_map(fn ($node) => $node->position['x'], $nodes)), round((float) ($at['y'] ?? 0)) - min(array_map(fn ($node) => $node->position['y'], $nodes))]
            : [40 * $pasted, 40 * $pasted];

        session()->put(self::CLIPBOARD_KEY, [...$clipboard, 'pasted' => $at === null ? $pasted : 0]);

        return $this->addCopies($workspace, $workflow, $nodes, $clipboard['edges'] ?? [], $dx, $dy);
    }

    /**
     * Add a copy of each of these nodes, and of the connections between
     * them, a little below and right of the originals. The clipboard is
     * left as it is.
     */
    public function duplicate(Request $request, Workspace $workspace, Workflow $workflow): RedirectResponse
    {
        Gate::authorize('edit-workflows', $workspace);

        $graph = $workflow->draft();
        $ids = array_values(array_filter($this->nodeIds($request), fn (string $id) => $graph->has($id)));

        if ($ids === []) {
            return $this->backToEditor($workspace, $workflow);
        }

        return $this->addCopies($workspace, $workflow, array_map(fn (string $id) => $graph->node($id), $ids), $this->edgesBetween($graph, $ids), 40, 40);
    }

    /**
     * Step the draft back to before the last change.
     */
    public function undo(Workspace $workspace, Workflow $workflow): RedirectResponse
    {
        $this->stepHistory($workflow, 'undo', 'redo');

        return $this->backToEditor($workspace, $workflow);
    }

    /**
     * Re-apply the last change undone.
     */
    public function redo(Workspace $workspace, Workflow $workflow): RedirectResponse
    {
        $this->stepHistory($workflow, 'redo', 'undo');

        return $this->backToEditor($workspace, $workflow);
    }

    /**
     * Restore the newest draft on $from, keeping the current one on $to.
     */
    protected function stepHistory(Workflow $workflow, string $from, string $to): void
    {
        Gate::authorize('edit-workflows', $workflow->workspace);

        $entries = session($this->sessionKey($workflow, $from), []);

        if ($entries === [] || $this->refusedWhileBehind($workflow)) {
            return;
        }

        $restored = array_pop($entries);
        session()->put($this->sessionKey($workflow, $from), $entries);
        $this->pushHistory($workflow, $to, $workflow->draft()->toArray());

        $this->save($workflow, WorkflowGraph::fromArray($restored), record: false);

        $selected = session($this->sessionKey($workflow, 'panel'))['node'] ?? null;

        if ($selected !== null && $workflow->draft()->has($selected)) {
            $this->selectNode($workflow, $selected);
        } else {
            $this->deselect($workflow);
        }
    }

    /**
     * @param  list<string>  $ids
     */
    protected function copyNodes(Workflow $workflow, array $ids, string $toastKey = 'workflows.edit.copied_n_nodes'): void
    {
        $graph = $workflow->draft();
        $ids = array_values(array_filter($ids, fn (string $id) => $graph->has($id)));

        if ($ids === []) {
            return;
        }

        session()->put(self::CLIPBOARD_KEY, [
            'nodes' => array_map(fn (string $id) => $graph->node($id)->toArray(), $ids),
            'edges' => $this->edgesBetween($graph, $ids),
            'pasted' => 0,
        ]);

        Inertia::flash('toast', ['text' => trans_choice($toastKey, count($ids), ['count' => count($ids)])]);
    }

    /**
     * Add copies of nodes with new ids, moved by an offset, with the
     * connections between them, and select the copies.
     *
     * @param  list<GraphNode>  $nodes
     * @param  list<array<string, mixed>>  $edges  connections between the nodes, by their original ids
     */
    protected function addCopies(Workspace $workspace, Workflow $workflow, array $nodes, array $edges, float|int $dx, float|int $dy): RedirectResponse
    {
        $graph = $workflow->draft();
        $newIds = [];

        foreach ($nodes as $node) {
            $id = $graph->freeId(preg_replace('/_\d+$/', '', $node->id) ?: $node->id);
            $newIds[$node->id] = $id;
            $graph = $graph->withNode(new GraphNode($id, $node->type, $node->name, $node->config, $node->retry, [
                'x' => $node->position['x'] + $dx,
                'y' => $node->position['y'] + $dy,
            ], $node->errorPath, $node->waitForAll, $node->masking));
        }

        foreach ($edges as $edge) {
            $source = $newIds[$edge['source'] ?? ''] ?? null;
            $target = $newIds[$edge['target'] ?? ''] ?? null;

            if ($source && $target) {
                $graph = $this->rules->connect($graph, $source, (string) ($edge['source_port'] ?? 'main'), $target);
            }
        }

        if (! $this->save($workflow, $graph)) {
            return $this->backToEditor($workspace, $workflow);
        }

        Inertia::flash('selectNodes', array_values($newIds));

        if (count($newIds) === 1) {
            $this->selectNode($workflow, array_values($newIds)[0]);

            return $this->backToEditor($workspace, $workflow, array_values($newIds)[0]);
        }

        $this->deselect($workflow);

        return redirect()->route('workspaces.workflows.edit', [$workspace, $workflow]);
    }

    /**
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    protected function edgesBetween(WorkflowGraph $graph, array $ids): array
    {
        return array_values(array_map(fn ($edge) => $edge->toArray(), array_filter(
            $graph->edges,
            fn ($edge) => in_array($edge->source, $ids, true) && in_array($edge->target, $ids, true),
        )));
    }

    /**
     * @return list<string>
     */
    protected function nodeIds(Request $request): array
    {
        $data = $request->validate(['nodes' => ['required', 'array'], 'nodes.*' => ['string']]);

        return array_values(array_map('strval', $data['nodes']));
    }

    /**
     * The output a newly added node attaches to: the first one with nothing
     * connected yet, else the first one.
     */
    protected function firstPort(WorkflowGraph $graph, GraphNode $node): string
    {
        $ports = app(NodeRegistry::class)->make($node->type)->ports($node->config);

        foreach ($ports as $port) {
            if ($graph->outgoing($node->id, $port) === []) {
                return $port;
            }
        }

        return $ports[0] ?? 'main';
    }
}
