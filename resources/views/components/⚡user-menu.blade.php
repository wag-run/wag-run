<?php

use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The account menu of the sidebar, or of the header on small screens. Its
 * unread count follows the person's inbox live.
 */
new class extends Component {
    #[Locked]
    public bool $mobile = false;

    /**
     * @return array<string, string>
     */
    public function getListeners(): array
    {
        return ['echo-private:users.'.Auth::id().',.inbox.changed' => '$refresh'];
    }

    #[Computed]
    public function unread(): int
    {
        return Auth::user()->unreadNotifications()->count();
    }
}; ?>

<div @class(['hidden lg:flex lg:flex-col' => ! $mobile])>
    @if ($mobile)
        <x-mobile-user-menu :unread="$this->unread" />
    @else
        <x-desktop-user-menu :unread="$this->unread" />
    @endif
</div>
