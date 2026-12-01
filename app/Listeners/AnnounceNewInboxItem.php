<?php

namespace App\Listeners;

use App\Events\InboxChanged;
use App\Models\User;
use Illuminate\Notifications\Events\NotificationSent;

class AnnounceNewInboxItem
{
    /**
     * Tell the person's open pages when a notification lands in their inbox.
     */
    public function handle(NotificationSent $event): void
    {
        if ($event->channel === 'database' && $event->notifiable instanceof User) {
            InboxChanged::for($event->notifiable);
        }
    }
}
