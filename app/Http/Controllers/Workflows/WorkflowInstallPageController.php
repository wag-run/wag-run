<?php

namespace App\Http\Controllers\Workflows;

use App\Http\Controllers\Controller;
use App\Models\Workspace;
use App\Services\WorkflowInstalls;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The page an install link opens: installs the workflow it holds straight
 * away when there is only one workspace to install it in, and otherwise
 * asks which one.
 */
class WorkflowInstallPageController extends Controller
{
    public function show(Request $request, string $token, WorkflowInstalls $installs): Response|RedirectResponse
    {
        $workflowName = $installs->held($token)['name'] ?? null;

        if (! $workflowName) {
            return $this->unavailable();
        }

        $workspaces = $installs->workspacesFor($request->user());

        abort_if($workspaces->isEmpty(), 403, __('workflows.install.you_cannot_edit_workflows'));

        if ($workspaces->count() === 1) {
            return $this->install($installs, $token, $workspaces->first(), $request);
        }

        return Inertia::render('public/workflow-install', [
            'title' => __('workflows.install.install_workflow'),
            'workflowName' => $workflowName,
            'workspaces' => $workspaces->map(fn (Workspace $workspace): array => ['id' => $workspace->id, 'name' => $workspace->name])->values(),
            'urls' => [
                'install' => route('workflow-installs.show.install', $token),
                'dashboard' => route('dashboard'),
            ],
        ]);
    }

    public function store(Request $request, string $token, WorkflowInstalls $installs): RedirectResponse
    {
        $validated = $request->validate(['workspaceId' => ['required', 'string']]);

        $workspace = $installs->workspacesFor($request->user())->firstWhere('id', $validated['workspaceId']);
        abort_if($workspace === null, 403);

        $workflow = $installs->install($token, $workspace, $request->user());

        if (! $workflow) {
            return back();
        }

        return redirect()->route('workspaces.workflows.edit', [$workspace, $workflow]);
    }

    private function install(WorkflowInstalls $installs, string $token, Workspace $workspace, Request $request): Response|RedirectResponse
    {
        $workflow = $installs->install($token, $workspace, $request->user());

        return $workflow ? redirect()->route('workspaces.workflows.edit', [$workspace, $workflow]) : $this->unavailable();
    }

    private function unavailable(): Response
    {
        return Inertia::render('public/workflow-install', [
            'title' => __('workflows.install.install_workflow'),
            'workflowName' => null,
            'workspaces' => [],
            'urls' => [
                'dashboard' => route('dashboard'),
            ],
        ]);
    }
}
