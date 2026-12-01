<?php

namespace App\Events;

use App\Models\Workflow;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A workflow's draft was saved, so editors showing an earlier revision of
 * it should refresh.
 */
class WorkflowDraftChanged implements ShouldBroadcast
{
    use Dispatchable;

    public function __construct(protected string $workflowId, public int $revision) {}

    public static function for(Workflow $workflow): void
    {
        self::dispatch($workflow->id, $workflow->draft_revision);
    }

    public function broadcastOn(): PresenceChannel
    {
        return new PresenceChannel('workflows.'.$this->workflowId);
    }

    public function broadcastAs(): string
    {
        return 'draft.changed';
    }
}
