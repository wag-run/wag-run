<?php

namespace App\Events;

use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Someone editing a workflow opened a node's settings, or closed them
 * (a null node), so the others can see which node they are working on.
 */
class EditorFocusChanged implements ShouldBroadcast
{
    use Dispatchable;

    public function __construct(protected string $workflowId, public string $user, public ?string $node) {}

    public function broadcastOn(): PresenceChannel
    {
        return new PresenceChannel('workflows.'.$this->workflowId);
    }

    public function broadcastAs(): string
    {
        return 'focus.changed';
    }
}
