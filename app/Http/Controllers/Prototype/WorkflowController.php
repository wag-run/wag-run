<?php

namespace App\Http\Controllers\Prototype;

use App\Engine\Graph\GraphNode;
use App\Engine\Graph\WorkflowGraph;
use App\Engine\NodeRegistry;
use App\Engine\Nodes\Triggers\ManualTrigger;
use App\Enums\NodeKind;
use App\Http\Controllers\Controller;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Services\Workflows;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Prototype: the workflows list as an Inertia page. Mirrors
 * pages::workflows.index, minus importing.
 */
class WorkflowController extends Controller
{
    public function index(Request $request, Workspace $workspace, NodeRegistry $registry): Response
    {
        $workflows = $workspace->workflows()
            ->with(['publishedVersion', 'owner', 'triggers'])
            ->withCount('executions')
            ->orderBy('name')
            ->get();

        return Inertia::render('workflows/index', [
            'title' => __('common.workflows').' · '.$workspace->name,
            'workspace' => ['id' => $workspace->id, 'name' => $workspace->name],
            'canEdit' => $request->user()->can('edit-workflows', $workspace),
            'canViewRuns' => $request->user()->can('view-executions', $workspace),
            'workflows' => $workflows->map(fn (Workflow $workflow): array => [
                'id' => $workflow->id,
                'name' => $workflow->name,
                'description' => $workflow->description,
                'publishedVersion' => $workflow->publishedVersion?->number,
                'hasUnpublishedChanges' => $workflow->publishedVersion !== null && $workflow->hasUnpublishedChanges(),
                'isEnabled' => (bool) $workflow->is_enabled,
                'triggers' => $this->triggerLabels($workflow, $registry),
                'runs' => $workflow->executions_count,
                'owner' => $workflow->owner?->name,
                'urls' => [
                    'edit' => route('workspaces.react.workflows.edit', [$workspace, $workflow]),
                    'export' => route('workspaces.workflows.export', [$workspace, $workflow]),
                    'runs' => route('workspaces.executions', [$workspace, 'workflow' => $workflow->id]),
                    'destroy' => route('workspaces.react.workflows.destroy', [$workspace, $workflow]),
                ],
            ])->all(),
            'urls' => ['store' => route('workspaces.react.workflows.store', $workspace)],
        ]);
    }

    public function store(Request $request, Workspace $workspace, Workflows $workflows): RedirectResponse
    {
        Gate::authorize('edit-workflows', $workspace);
        $validated = $request->validate(['name' => ['required', 'string', 'max:255']]);

        $graph = WorkflowGraph::empty()->withNode(new GraphNode('manual', ManualTrigger::type(), __('workflows.index.run_manually'), position: ['x' => 80, 'y' => 160]));
        $workflow = $workflows->create($workspace, $validated['name'], $request->user(), $graph);

        return to_route('workspaces.react.workflows.edit', [$workspace, $workflow]);
    }

    public function destroy(Workspace $workspace, Workflow $workflow, Workflows $workflows): RedirectResponse
    {
        Gate::authorize('edit-workflows', $workspace);

        $workflows->delete($workflow);

        Inertia::flash('toast', ['text' => __('workflows.index.workflow_deleted')]);

        return back();
    }

    protected function triggerLabels(Workflow $workflow, NodeRegistry $registry): string
    {
        return collect($workflow->draft()->nodes)
            ->filter(fn ($node) => $registry->has($node->type) && $registry->make($node->type)->kind() === NodeKind::Trigger)
            ->map(fn ($node) => $registry->make($node->type)->label())
            ->unique()
            ->join(', ');
    }
}
