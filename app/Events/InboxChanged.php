<?php

namespace App\Events;

use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A person's inbox gained an item or had items read, so the unread count
 * on their open pages is out of date.
 */
class InboxChanged implements ShouldBroadcast
{
    use Dispatchable;

    public function __construct(protected string $userId) {}

    public static function for(User $user): void
    {
        self::dispatch($user->id);
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('users.'.$this->userId);
    }

    public function broadcastAs(): string
    {
        return 'inbox.changed';
    }
}
