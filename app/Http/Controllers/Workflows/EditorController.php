<?php

namespace App\Http\Controllers\Workflows;

use App\Engine\Definitions\Field;
use App\Engine\Editor\CanvasMapper;
use App\Engine\Editor\ConfigForm;
use App\Engine\Editor\ConnectionRules;
use App\Engine\Editor\FieldFacts;
use App\Engine\Graph\GraphNode;
use App\Engine\Graph\WorkflowGraph;
use App\Engine\Node;
use App\Engine\NodeRegistry;
use App\Events\EditorFocusChanged;
use App\Exceptions\DraftChanged;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Services\Workflows;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * What the workflow editor's controllers share. The editor keeps, in the
 * session and per workflow, what the Livewire editor kept on its component:
 * the draft revision the canvas shows, the undo and redo history, and the
 * selected node's settings panel as it was loaded (its "panel"), so a save
 * over someone else's change to that node is refused, and the rows typed
 * into a list stay even while they are still empty and not saved.
 */
abstract class EditorController extends Controller
{
    /**
     * Draft states to step back to and forward again, newest last.
     */
    public const HISTORY_LIMIT = 50;

    public const CLIPBOARD_KEY = 'workflow_editor.clipboard';

    protected function sessionKey(Workflow $workflow, string $name): string
    {
        return "workflow_editor.{$workflow->id}.{$name}";
    }

    /**
     * Start the editor afresh for someone arriving at it: no history, the
     * canvas at the saved draft, and no node open.
     */
    protected function arrive(Workflow $workflow): void
    {
        session()->forget([
            $this->sessionKey($workflow, 'undo'),
            $this->sessionKey($workflow, 'redo'),
            $this->sessionKey($workflow, 'changed_by'),
            $this->sessionKey($workflow, 'panel'),
        ]);
        session()->put($this->sessionKey($workflow, 'seen'), $workflow->draft_revision);
        session()->put($this->sessionKey($workflow, 'settings'), $this->fingerprintSettings($workflow));
    }

    /**
     * The draft revision the canvas shows. Behind the saved one, someone
     * else has changed the draft since.
     */
    protected function seenRevision(Workflow $workflow): int
    {
        return (int) session($this->sessionKey($workflow, 'seen'), $workflow->draft_revision);
    }

    protected function draftIsBehind(Workflow $workflow): bool
    {
        return $workflow->draft_revision !== $this->seenRevision($workflow);
    }

    /**
     * The person whose change to the draft this editor has not shown yet.
     */
    protected function changedBy(Workflow $workflow): ?User
    {
        $id = session($this->sessionKey($workflow, 'changed_by'));

        return $id === null ? $workflow->draftUpdatedBy : User::find($id);
    }

    /**
     * The toolbar's notice that the draft has changed, naming who changed
     * it, or null while the editor shows the saved draft.
     */
    protected function draftChangedLabel(Workflow $workflow): ?string
    {
        if (! $this->draftIsBehind($workflow)) {
            return null;
        }

        $editor = $this->changedBy($workflow);

        return match (true) {
            $editor === null => __('workflows.edit.changed_by_someone_else_reload'),
            $editor->is(Auth::user()) => __('workflows.edit.changed_in_another_tab_reload'),
            default => __('workflows.edit.changed_by_name_reload', ['name' => $editor->name]),
        };
    }

    /**
     * Tell the person that what they did was not done, because the draft
     * or the node has changed, and offer to reload.
     */
    protected function refuseAsChanged(Workflow $workflow, string $message): void
    {
        $editor = $this->changedBy($workflow);

        Inertia::flash('draftChanged', [
            'title' => $editor && ! $editor->is(Auth::user()) ? __('workflows.edit.name_changed_this_draft', ['name' => $editor->name]) : __('workflows.edit.this_draft_has_changed'),
            'message' => $message,
        ]);
    }

    /**
     * Refuse an action that would undo or publish changes the person has
     * not seen. True when it was refused.
     */
    protected function refusedWhileBehind(Workflow $workflow): bool
    {
        if (! $this->draftIsBehind($workflow)) {
            return false;
        }

        $this->refuseAsChanged($workflow, __('workflows.edit.draft_changed_so_not_done'));

        return true;
    }

    protected function fingerprintNode(?GraphNode $node): ?string
    {
        return $node ? md5(json_encode([$node->type, $node->name, $node->config, $node->retry, $node->errorPath, $node->waitForAll, $node->masking])) : null;
    }

    protected function fingerprintSettings(Workflow $workflow): string
    {
        return md5(json_encode($workflow->only(['name', 'description', 'concurrency', 'is_enabled', 'retention_days', 'max_runs_per_minute'])));
    }

    /**
     * The node type behind a node, when the registry knows it.
     */
    protected function definitionOf(?GraphNode $node): ?Node
    {
        $registry = app(NodeRegistry::class);

        return $node && $registry->has($node->type) ? $registry->make($node->type) : null;
    }

    /**
     * The selected node's settings panel: its id, the node as it was when
     * the panel loaded it, and what is in the panel's fields.
     *
     * @return array{node: string, fingerprint: ?string, nodeName: string, form: array<string, mixed>, retry: array{max_retries: int|string, backoff_seconds: int|string}, retryEnabled: bool, errorPath: bool, waitForAll: bool}|null
     */
    protected function panel(Workflow $workflow): ?array
    {
        $panel = session($this->sessionKey($workflow, 'panel'));

        return is_array($panel) && $workflow->draft()->has($panel['node']) ? $panel : null;
    }

    /**
     * @param  array<string, mixed>  $panel
     */
    protected function putPanel(Workflow $workflow, array $panel): void
    {
        session()->put($this->sessionKey($workflow, 'panel'), $panel);
    }

    /**
     * Open a node's settings, loading them from the draft, and tell the
     * others which node it is.
     */
    protected function selectNode(Workflow $workflow, string $nodeId): void
    {
        $graph = $workflow->draft();

        if (! $graph->has($nodeId)) {
            return;
        }

        $focusMoved = session($this->sessionKey($workflow, 'panel'))['node'] ?? null;
        $focusMoved = $focusMoved !== $nodeId;
        $node = $graph->node($nodeId);
        $definition = $this->definitionOf($node);

        $this->putPanel($workflow, [
            'node' => $nodeId,
            'fingerprint' => $this->fingerprintNode($node),
            'nodeName' => $node->name,
            'form' => $definition ? ConfigForm::toForm($definition, $node->config) : [],
            'retry' => ['max_retries' => $node->retry['max_retries'] ?? 0, 'backoff_seconds' => $node->retry['backoff_seconds'] ?? 30],
            'retryEnabled' => (int) ($node->retry['max_retries'] ?? 0) > 0,
            'errorPath' => $node->errorPath,
            'waitForAll' => $node->waitForAll,
        ]);

        if ($focusMoved) {
            $this->announceFocus($workflow, $nodeId);
        }
    }

    protected function deselect(Workflow $workflow): void
    {
        $hadPanel = session()->has($this->sessionKey($workflow, 'panel'));
        session()->forget($this->sessionKey($workflow, 'panel'));

        if ($hadPanel) {
            $this->announceFocus($workflow, null);
        }
    }

    /**
     * Tell the others on this workflow which node's settings this person
     * has open. People who can only view it are not announced.
     */
    protected function announceFocus(Workflow $workflow, ?string $nodeId): void
    {
        if (Auth::user()->can('edit-workflows', $workflow->workspace)) {
            EditorFocusChanged::dispatch($workflow->id, Auth::id(), $nodeId);
        }
    }

    /**
     * Whether the selected node is still as it was when its settings loaded.
     */
    protected function selectedNodeIsCurrent(Workflow $workflow): bool
    {
        $panel = $this->panel($workflow);

        return $panel !== null && $panel['fingerprint'] === $this->fingerprintNode($workflow->draft()->node($panel['node']));
    }

    /**
     * What the selected node's reference fields point at, for fields that
     * depend on them.
     *
     * @param  array<string, mixed>  $form
     * @return array<string, string>
     */
    protected function fieldFacts(Workflow $workflow, ?Node $definition, array $form): array
    {
        return $definition ? FieldFacts::for($definition, $form, FieldFacts::storeEntries($workflow->workspace), $workflow->draft()->variables) : [];
    }

    /**
     * Save the draft, recording the change for undo. A change made on top
     * of someone else's keeps their change and the editor stays behind, so
     * the toolbar can name them. False when the draft changed under the
     * save, so nothing was saved.
     */
    protected function save(Workflow $workflow, WorkflowGraph $graph, bool $record = true): bool
    {
        Gate::authorize('edit-workflows', $workflow->workspace);

        $current = $workflow->draft()->toArray();

        if ($record && $current !== $graph->toArray()) {
            $this->pushHistory($workflow, 'undo', $current);
            session()->forget($this->sessionKey($workflow, 'redo'));
        }

        $wasBehind = $this->draftIsBehind($workflow);
        $nodeWasCurrent = $this->selectedNodeIsCurrent($workflow);

        if ($wasBehind && ! session()->has($this->sessionKey($workflow, 'changed_by'))) {
            session()->put($this->sessionKey($workflow, 'changed_by'), (string) $workflow->draft_updated_by);
        }

        try {
            app(Workflows::class)->saveDraft($workflow, $graph, Auth::user());
        } catch (DraftChanged) {
            $workflow->refresh();
            $this->refuseAsChanged($workflow, __('workflows.edit.draft_changed_so_not_done'));

            return false;
        }

        if (! $wasBehind) {
            session()->put($this->sessionKey($workflow, 'seen'), $workflow->draft_revision);
        }

        if ($nodeWasCurrent && ($panel = $this->panel($workflow)) !== null) {
            $this->putPanel($workflow, [...$panel, 'fingerprint' => $this->fingerprintNode($workflow->draft()->node($panel['node']))]);
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $graph
     */
    protected function pushHistory(Workflow $workflow, string $stack, array $graph): void
    {
        $entries = session($this->sessionKey($workflow, $stack), []);
        $entries[] = $graph;

        session()->put($this->sessionKey($workflow, $stack), array_slice($entries, -self::HISTORY_LIMIT));
    }

    protected function hasHistory(Workflow $workflow, string $stack): bool
    {
        return session($this->sessionKey($workflow, $stack), []) !== [];
    }

    /**
     * Show the saved draft, and reload the selected node's settings unless
     * nobody else touched that node, so what was typed there stays.
     */
    protected function reloadDraft(Workflow $workflow): void
    {
        session()->put($this->sessionKey($workflow, 'seen'), $workflow->draft_revision);
        session()->forget([$this->sessionKey($workflow, 'changed_by'), $this->sessionKey($workflow, 'undo'), $this->sessionKey($workflow, 'redo')]);

        $panel = session($this->sessionKey($workflow, 'panel'));

        if (! is_array($panel)) {
            return;
        }

        if (! $workflow->draft()->has($panel['node'])) {
            $this->deselect($workflow);
        } elseif (! $this->selectedNodeIsCurrent($workflow)) {
            $this->selectNode($workflow, $panel['node']);
        }
    }

    /**
     * Re-attach a node's connections after its ports moved.
     *
     * @param  array<string, string|null>  $moves  old port => new port, null to drop
     */
    protected function graphWithMovedPorts(WorkflowGraph $graph, string $nodeId, array $moves): WorkflowGraph
    {
        $moved = array_values(array_filter($graph->outgoing($nodeId), fn ($edge) => array_key_exists($edge->sourcePort, $moves)));

        foreach ($moved as $edge) {
            $graph = $graph->withoutEdge($edge->source, $edge->sourcePort, $edge->target);
        }

        foreach ($moved as $edge) {
            if ($moves[$edge->sourcePort] !== null) {
                $graph = app(ConnectionRules::class)->connect($graph, $nodeId, $moves[$edge->sourcePort], $edge->target);
            }
        }

        return $graph;
    }

    /**
     * The definition of the list a row is added to or removed from: one of
     * the node's fields, or a list inside one of its rows.
     */
    protected function listDefinition(?Node $definition, string $field): ?Field
    {
        [$name, $row, $sub] = array_pad(explode('.', $field, 3), 3, null);
        $list = collect($definition?->inputs() ?? [])->firstWhere('name', $name);

        if ($row === null) {
            return $list;
        }

        return ctype_digit($row) && $sub !== null && ! str_contains($sub, '.')
            ? collect($list?->fields ?? [])->first(fn (Field $nested) => $nested->name === $sub && $nested->type === Field::LIST)
            : null;
    }

    /**
     * The canvas, as CanvasMapper draws it, with each node's icon, for React Flow.
     *
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    protected function canvas(WorkflowGraph $graph): array
    {
        $canvas = app(CanvasMapper::class)->toCanvas($graph);
        $canvas['nodes'] = array_map(function (array $node): array {
            $node['type'] = ($node['data']['isNote'] ?? false) ? 'note' : 'wag';
            $node['data']['iconHtml'] = self::iconHtml($node['data']['icon']);

            return $node;
        }, $canvas['nodes']);

        return $canvas;
    }

    /**
     * A Flux icon as HTML, for the canvas nodes, which draw it as it is.
     */
    public static function iconHtml(string $name): string
    {
        static $rendered = [];

        return $rendered[$name] ??= Blade::render('<flux:icon :icon="$icon" variant="mini" class="size-4" />', ['icon' => $name]);
    }

    /**
     * Back to the editor, keeping the selected node open.
     */
    protected function backToEditor(Workspace $workspace, Workflow $workflow, ?string $node = null): RedirectResponse
    {
        $node ??= $this->panel($workflow)['node'] ?? null;

        return redirect()->to(route('workspaces.workflows.edit', [$workspace, $workflow, ...($node !== null ? ['node' => $node] : [])]));
    }
}
