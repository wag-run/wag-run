<?php

namespace Tests\Feature;

use App\Engine\Graph\WorkflowGraph;
use App\Enums\ExecutionStatus;
use App\Enums\WorkspaceRole;
use App\Events\ExecutionsChanged;
use App\Events\InboxChanged;
use App\Events\WorkflowDraftChanged;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Notifications\WorkflowNotification;
use App\Services\Workflows;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class LiveUpdatesTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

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

        $this->actingAs($this->user)->post(route('inbox.mark-all-read'))->assertRedirect();

        Event::assertDispatched(InboxChanged::class);
        $this->assertSame(0, $this->user->unreadNotifications()->count());
    }

    public function test_the_account_menu_listens_for_inbox_changes_and_shows_the_unread_count(): void
    {
        $this->notifyUser();

        $this->actingAs($this->user)->get(route('inbox'))
            ->assertInertia(fn (Assert $page) => $page->where('inboxUnread', 1));

        $this->actingAs($this->user)
            ->get(route('inbox'), ['X-Inertia' => 'true', 'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request())])
            ->assertJsonPath('liveProps.inboxUnread.listeners', [['channel' => ['name' => 'users.'.$this->user->id, 'type' => 'private'], 'events' => ['inbox.changed']]]);

        $this->user->unreadNotifications()->update(['read_at' => now()]);

        $this->actingAs($this->user)->get(route('inbox'))
            ->assertInertia(fn (Assert $page) => $page->where('inboxUnread', 0));
    }

    public function test_the_inbox_page_listens_for_inbox_changes_and_shows_new_items(): void
    {
        $this->actingAs($this->user)->get(route('inbox'))
            ->assertInertia(fn (Assert $page) => $page->component('inbox/index')->has('items.data', 0));

        $this->actingAs($this->user)
            ->get(route('inbox'), ['X-Inertia' => 'true', 'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request())])
            ->assertJsonPath('liveProps.items.listeners', [['channel' => ['name' => 'users.'.$this->user->id, 'type' => 'private'], 'events' => ['inbox.changed']]]);

        $this->notifyUser();

        $this->actingAs($this->user)->get(route('inbox'))
            ->assertInertia(fn (Assert $page) => $page->where('items.data.0.title', 'Deploy finished'));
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

    public function test_saving_a_draft_tells_the_workflows_channel_its_new_revision(): void
    {
        $workflow = Workflow::factory()->for($this->workspace)->create();

        Event::fake([WorkflowDraftChanged::class]);

        app(Workflows::class)->saveDraft($workflow, WorkflowGraph::fromArray(['nodes' => [['id' => 'start', 'type' => 'core.manual_trigger', 'name' => 'Start']], 'edges' => []]), $this->user);

        Event::assertDispatched(fn (WorkflowDraftChanged $event) => $event->revision === 1
            && $event->broadcastOn() == new PresenceChannel('workflows.'.$workflow->id)
            && $event->broadcastAs() === 'draft.changed');
    }

    public function test_renaming_a_workflow_does_not_tell_editors_the_draft_changed(): void
    {
        $workflow = Workflow::factory()->for($this->workspace)->create();

        Event::fake([WorkflowDraftChanged::class]);

        $workflow->update(['name' => 'Renamed']);

        Event::assertNotDispatched(WorkflowDraftChanged::class);
    }

    public function test_the_workflow_channel_lists_editors_and_viewers_and_refuses_everyone_else(): void
    {
        $this->useReverb();
        $workflow = Workflow::factory()->for($this->workspace)->create();
        $viewer = User::factory()->memberOf($this->workspace, WorkspaceRole::Viewer)->create(['name' => 'Riley Park']);
        $outsider = User::factory()->memberOf(Workspace::factory()->create(), WorkspaceRole::Admin)->create();
        $join = ['socket_id' => '1234.5678', 'channel_name' => 'presence-workflows.'.$workflow->id];

        $editor = json_decode($this->actingAs($this->user)->post('/broadcasting/auth', $join)->assertOk()->json('channel_data'), true);
        $this->assertSame($this->user->id, $editor['user_info']['id']);
        $this->assertFalse($editor['user_info']['view_only']);

        $viewing = json_decode($this->actingAs($viewer)->post('/broadcasting/auth', $join)->assertOk()->json('channel_data'), true);
        $this->assertSame(['id' => $viewer->id, 'name' => 'Riley Park', 'initials' => 'RP', 'view_only' => true], $viewing['user_info']);

        $this->actingAs($outsider)->post('/broadcasting/auth', $join)->assertForbidden();
    }

    public function test_starting_a_run_and_each_status_change_is_announced_to_the_workspaces_runs_channel(): void
    {
        $this->registerFixtureNodes();
        $workflow = $this->publishedWorkflow($this->graph(['start' => 'start', 'nap' => 'pause'], ['start->nap']), $this->workspace);

        Event::fake([ExecutionsChanged::class]);

        $execution = $this->runWorkflow($workflow);

        Event::assertDispatched(fn (ExecutionsChanged $event) => $event->broadcastOn() == new PrivateChannel('workspaces.'.$this->workspace->id.'.executions')
            && $event->broadcastAs() === 'executions.changed');
        $announced = Event::dispatched(ExecutionsChanged::class)->count();

        $execution->update(['output' => ['note' => 'unrelated']]);
        Event::assertDispatchedTimes(ExecutionsChanged::class, $announced);

        $execution->update(['status' => ExecutionStatus::Cancelled]);
        Event::assertDispatchedTimes(ExecutionsChanged::class, $announced + 1);
    }

    public function test_the_runs_list_listens_for_its_workspaces_runs_changing(): void
    {
        $page = $this->actingAs($this->user)->get(route('workspaces.executions', $this->workspace))->viewData('page');

        $this->assertSame([[
            'channel' => ['name' => 'workspaces.'.$this->workspace->id.'.executions', 'type' => 'private'],
            'events' => ['executions.changed'],
        ]], $page['liveProps']['executions']['listeners']);
    }

    public function test_only_people_who_can_view_a_workspaces_runs_can_join_its_runs_channel(): void
    {
        $this->useReverb();
        $guest = User::factory()->memberOf($this->workspace, WorkspaceRole::Guest)->create();
        $outsider = User::factory()->memberOf(Workspace::factory()->create(), WorkspaceRole::Admin)->create();
        $join = ['socket_id' => '1234.5678', 'channel_name' => 'private-workspaces.'.$this->workspace->id.'.executions'];

        $this->actingAs($this->user)->post('/broadcasting/auth', $join)->assertOk();
        $this->actingAs($guest)->post('/broadcasting/auth', $join)->assertForbidden();
        $this->actingAs($outsider)->post('/broadcasting/auth', $join)->assertForbidden();
    }
}
