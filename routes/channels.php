<?php

use App\Models\User;
use App\Models\Workflow;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('users.{id}', fn (User $user, string $id): bool => $user->id === $id);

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
