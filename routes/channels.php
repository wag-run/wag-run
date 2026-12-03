<?php

use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('users.{id}', fn (User $user, string $id): bool => $user->id === $id);

/*
 * Everyone with a workspace's Runs list open. Keyed by the workspace's id,
 * not the slug in its URL, so renaming a workspace doesn't move it.
 */
Broadcast::channel('workspaces.{id}.executions', function (User $user, int $id): bool {
    $workspace = Workspace::query()->find($id);

    return $workspace !== null && $user->can('view-executions', $workspace);
});

/*
 * Everyone who has a workflow open in the editor. People who can only view
 * it are listed too, marked as such.
 */
Broadcast::channel('workflows.{workflow}', function (User $user, Workflow $workflow): array|false {
    if (! $user->can('view-workflows', $workflow->workspace)) {
        return false;
    }

    return [
        'id' => $user->id,
        'name' => $user->name,
        'initials' => $user->initials(),
        'view_only' => ! $user->can('edit-workflows', $workflow->workspace),
    ];
});
