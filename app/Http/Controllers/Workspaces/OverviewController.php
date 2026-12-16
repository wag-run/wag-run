<?php

namespace App\Http\Controllers\Workspaces;

use App\Enums\AssignmentStatus;
use App\Enums\AssignmentType;
use App\Enums\WorkspacePermission;
use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Models\Workflow;
use App\Models\Workspace;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A workspace's front page: the approvals and tasks waiting on the
 * signed-in person and, for those who can see workflows, the workspace's
 * counts and latest workflows.
 */
class OverviewController extends Controller
{
    public function __invoke(Request $request, Workspace $workspace): Response
    {
        $canViewWorkflows = (bool) $request->user()->roleIn($workspace)?->can(WorkspacePermission::ViewWorkflows);

        $pendingAssignments = $workspace->assignments()
            ->with('execution.workflow')
            ->where('assignee_id', $request->user()->id)
            ->where('status', AssignmentStatus::Pending)
            ->oldest('due_at')
            ->get();

        return Inertia::render('workspaces/overview', [
            'title' => $workspace->name,
            'workspaceName' => $workspace->name,
            'inboxUrl' => route('inbox'),
            'pendingAssignments' => $pendingAssignments->map(fn (Assignment $assignment): array => [
                'id' => $assignment->id,
                'title' => $assignment->title,
                'icon' => $assignment->type === AssignmentType::Approval ? 'check-badge' : 'clipboard-document-check',
                'typeLabel' => $assignment->type->label(),
                'workflowName' => $assignment->execution->workflow->name,
                'due' => $assignment->isPending() && $assignment->due_at ? $assignment->due_at->diffForHumans() : null,
                'statusLabel' => $assignment->status->label(),
                'statusColor' => $assignment->status->color(),
                'url' => route('workspaces.inbox.show', [$workspace, $assignment]),
            ])->values(),
            'canViewWorkflows' => $canViewWorkflows,
            'cards' => $canViewWorkflows ? [
                ['key' => 'data_store', 'label' => __('common.data_store'), 'count' => $workspace->storeEntries()->count(), 'url' => route('workspaces.data-store', $workspace), 'icon' => 'circle-stack'],
                ['key' => 'secrets', 'label' => __('common.secrets'), 'count' => $workspace->secrets()->count(), 'url' => route('workspaces.secrets', $workspace), 'icon' => 'lock-closed'],
                ['key' => 'credentials', 'label' => __('common.credentials'), 'count' => $workspace->credentials()->count(), 'url' => route('workspaces.credentials', $workspace), 'icon' => 'key'],
                ['key' => 'members', 'label' => __('common.members'), 'count' => $workspace->members()->count(), 'url' => route('workspaces.members', $workspace), 'icon' => 'users'],
            ] : [],
            'workflowsUrl' => route('workspaces.workflows', $workspace),
            'workflows' => $canViewWorkflows
                ? $workspace->workflows()->with('publishedVersion')->latest('updated_at')->limit(8)->get()->map(fn (Workflow $workflow): array => [
                    'id' => $workflow->id,
                    'name' => $workflow->name,
                    'version' => $workflow->publishedVersion?->number,
                    'url' => route('workspaces.workflows.edit', [$workspace, $workflow]),
                ])->values()
                : [],
        ]);
    }
}
