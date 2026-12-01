<?php

namespace Tests\Feature;

use App\Enums\WorkspaceRole;
use App\Events\InboxChanged;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\WorkflowNotification;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\TestCase;

class LiveUpdatesTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = Workspace::factory()->create();
        $this->user = User::factory()->memberOf($this->workspace, WorkspaceRole::Editor)->create();
    }

    /**
     * Use Reverb as it is in production, with this app's channels registered on it.
     */
    private function useReverb(): void
    {
        config(['broadcasting.default' => 'reverb']);

        require base_path('routes/channels.php');
    }

    private function notifyUser(): void
    {
        $this->user->notify(new WorkflowNotification('Deploy finished', 'All good.', null, $this->workspace->id, ['database']));
    }

    public function test_a_new_inbox_item_is_announced_to_the_persons_own_channel(): void
    {
        Event::fake([InboxChanged::class]);

        $this->notifyUser();

        Event::assertDispatched(fn (InboxChanged $event) => $event->broadcastOn() == new PrivateChannel('users.'.$this->user->id)
            && $event->broadcastAs() === 'inbox.changed');
    }

    public function test_reading_inbox_items_is_announced_too(): void
    {
        $this->notifyUser();

        Event::fake([InboxChanged::class]);

        Livewire::actingAs($this->user)->test('pages::inbox.index')->call('markAllRead');

        Event::assertDispatched(InboxChanged::class);
    }

    public function test_the_account_menu_listens_for_inbox_changes_and_shows_the_unread_count(): void
    {
        $this->notifyUser();

        $menu = Livewire::actingAs($this->user)->test('user-menu')
            ->assertSeeInOrder(['data-test="inbox-count"', '1'], false);

        $this->assertSame(['echo-private:users.'.$this->user->id.',.inbox.changed' => '$refresh'], $menu->instance()->getListeners());

        $this->user->unreadNotifications()->update(['read_at' => now()]);

        $menu->call('$refresh')->assertDontSee('data-test="inbox-count"', false);
    }

    public function test_people_can_only_join_their_own_channel(): void
    {
        $this->useReverb();
        $other = User::factory()->memberOf($this->workspace, WorkspaceRole::Editor)->create();

        $this->actingAs($this->user)
            ->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-users.'.$this->user->id])
            ->assertOk();

        $this->actingAs($this->user)
            ->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-users.'.$other->id])
            ->assertForbidden();
    }

    public function test_signed_in_pages_carry_the_socket_settings_and_sign_in_pages_do_not(): void
    {
        $this->useReverb();

        $this->get(route('login'))->assertOk()->assertDontSee('name="wag-reverb"', false);

        $this->actingAs($this->user)->get(route('workspaces.show', $this->workspace))
            ->assertOk()
            ->assertSee('name="wag-reverb"', false)
            ->assertSee(config('broadcasting.connections.reverb.key'))
            ->assertDontSee(config('broadcasting.connections.reverb.secret'));
    }
}
