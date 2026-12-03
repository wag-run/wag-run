<?php

namespace App\Events;

use App\Models\Execution;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A run in a workspace started, was queued, or changed status, so open Runs
 * lists of that workspace are out of date.
 */
class ExecutionsChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(protected int $workspaceId) {}

    public static function for(Execution $execution): void
    {
        self::dispatch($execution->workspace_id);
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('workspaces.'.$this->workspaceId.'.executions');
    }

    public function broadcastAs(): string
    {
        return 'executions.changed';
    }
}
