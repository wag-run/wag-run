<?php

namespace App\Http\Controllers\Admin;

use App\Models\Organization;
use App\Models\Workspace;
use App\Services\WorkspaceManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Org settings › Workspaces: every workspace in the organization with its
 * roll-up counts, and creating, renaming, and deleting them.
 */
class WorkspacesController extends AdminController
{
    public function index(): Response
    {
        $workspaces = Workspace::query()
            ->where('organization_id', Organization::current()?->id)
            ->withCount(['members', 'storeEntries', 'secrets', 'credentials'])
            ->orderBy('name')
            ->get();

        return $this->render('admin/workspaces', __('admin.workspaces.title'), [
            'workspaces' => $workspaces->map(fn (Workspace $workspace): array => [
                'id' => $workspace->id,
                'name' => $workspace->name,
                'slug' => $workspace->slug,
                'url' => route('workspaces.show', $workspace),
                'members' => ['count' => $workspace->members_count, 'url' => route('workspaces.members', $workspace)],
                'storeEntries' => ['count' => $workspace->store_entries_count, 'url' => route('workspaces.data-store', $workspace)],
                'secrets' => ['count' => $workspace->secrets_count, 'url' => route('workspaces.secrets', $workspace)],
                'credentials' => ['count' => $workspace->credentials_count, 'url' => route('workspaces.credentials', $workspace)],
                'updateUrl' => route('admin.workspaces.update', $workspace->id),
                'deleteUrl' => route('admin.workspaces.destroy', $workspace->id),
            ])->values(),
            'storeUrl' => route('admin.workspaces.store'),
        ]);
    }

    public function store(Request $request, WorkspaceManager $workspaces): RedirectResponse
    {
        $this->authorizeAdmin();

        $validated = $request->validate(['name' => ['required', 'string', 'max:100']]);

        $workspaces->create(Organization::current(), $validated['name']);

        Inertia::flash('toast', ['text' => __('admin.workspaces.workspace_saved'), 'variant' => 'success']);

        return back();
    }

    public function update(Request $request, WorkspaceManager $workspaces, int $workspace): RedirectResponse
    {
        $this->authorizeAdmin();

        $validated = $request->validate(['name' => ['required', 'string', 'max:100']]);

        $workspaces->rename($this->findWorkspace($workspace), $validated['name']);

        Inertia::flash('toast', ['text' => __('admin.workspaces.workspace_saved'), 'variant' => 'success']);

        return back();
    }

    public function destroy(WorkspaceManager $workspaces, int $workspace): RedirectResponse
    {
        $this->authorizeAdmin();

        $workspaces->delete($this->findWorkspace($workspace));

        Inertia::flash('toast', ['text' => __('admin.workspaces.workspace_deleted')]);

        return back();
    }

    protected function findWorkspace(int $id): Workspace
    {
        return Workspace::query()->where('organization_id', Organization::current()?->id)->findOrFail($id);
    }
}
