<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    /**
     * Send the user to the workspace they last used, or the first one they can
     * open. Users without any workspace see an empty state.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        /** @var User $user */
        $user = $request->user();
        $workspaces = $user->accessibleWorkspaces();

        $workspace = $workspaces->firstWhere('id', $user->current_workspace_id) ?? $workspaces->first();

        if ($workspace) {
            return redirect()->route('workspaces.show', $workspace);
        }

        return Inertia::render('dashboard', [
            'title' => __('common.dashboard'),
            'createWorkspaceUrl' => $user->isOrgAdmin() ? route('admin.workspaces') : null,
        ]);
    }
}
