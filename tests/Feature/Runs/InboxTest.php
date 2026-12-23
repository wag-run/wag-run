<?php

namespace Tests\Feature\Runs;

use App\Enums\AssignmentStatus;
use App\Enums\ExecutionStatus;
use App\Enums\WorkspaceRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Assignment;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\AssignmentNotification;
use App\Notifications\WorkflowNotification;
use App\Services\Assignments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class InboxTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    private function startApproval(Workspace $workspace, User $approver): Assignment
    {
        $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger',
                'approve' => ['core.approval', ['approvers' => [$approver->id], 'title' => 'Refund order 42']],
                'refund' => ['core.compose', ['template' => 'refunded']]],
            ['start->approve', 'approve:approved->refund'],
        ), $workspace));

        return Assignment::sole();
    }

    public function test_a_guest_assignee_is_notified_sees_it_in_their_inbox_and_approves_it(): void
    {
        $workspace = Workspace::factory()->create();
        $approver = User::factory()->orgMember()->create();

        $assignment = $this->startApproval($workspace, $approver);

        $this->assertSame($assignment->id, $approver->notifications()->where('type', AssignmentNotification::class)->sole()->data['assignment_id']);
        $this->assertSame(WorkspaceRole::Guest, $approver->roleIn($workspace));

        $this->actingAs($approver)->get(route('workspaces.show', $workspace))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('pendingAssignments.0.title', 'Refund order 42'));
        $this->actingAs($approver)->get(route('inbox'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('inbox/index')->where('items.data.0.title', 'Approval requested: Refund order 42'));

        $this->actingAs($approver)->get(route('workspaces.inbox.show', [$workspace, $assignment]))
            ->assertInertia(fn (Assert $page) => $page->component('inbox/show')->where('runLink', null));

        $this->actingAs($approver)->post(route('workspaces.inbox.approve', [$workspace, $assignment]), ['comment' => 'Fine by me'])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.variant', 'success')
            ->assertInertiaFlash('toast.text', 'Approved. The workflow continues.');

        $assignment->refresh();
        $this->assertSame(AssignmentStatus::Approved, $assignment->status);
        $this->actingAs($approver)->get(route('workspaces.inbox.show', [$workspace, $assignment]))
            ->assertInertia(fn (Assert $page) => $page->where('answer.by', fn (string $by) => str_starts_with($by, 'Answered by '.$approver->name)));
        $this->assertSame('Fine by me', $assignment->response['comment']);
        $this->assertSame(ExecutionStatus::Complete, $assignment->execution->status);
    }

    public function test_the_user_menu_links_to_the_inbox_and_counts_what_waits_there(): void
    {
        $workspace = Workspace::factory()->create();
        $approver = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();

        $this->actingAs($approver)->get(route('workspaces.show', $workspace))
            ->assertInertia(fn (Assert $page) => $page->where('appUrls.inbox', route('inbox'))->where('inboxUnread', 0));

        $this->startApproval($workspace, $approver);

        $this->actingAs($approver)->get(route('workspaces.show', $workspace))
            ->assertInertia(fn (Assert $page) => $page->where('appUrls.inbox', route('inbox'))->where('inboxUnread', 1));
    }

    public function test_the_user_menu_keeps_its_links_on_a_page_with_links_of_its_own(): void
    {
        $workspace = Workspace::factory()->create();
        $editor = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();

        $this->actingAs($editor)->get(route('workspaces.workflows', $workspace))
            ->assertInertia(fn (Assert $page) => $page
                ->where('urls.store', route('workspaces.workflows.store', $workspace))
                ->where('appUrls.inbox', route('inbox'))
                ->where('appUrls.preferences', route('profile.edit'))
                ->where('appUrls.logout', route('logout')));
    }

    public function test_a_task_form_is_validated_before_the_run_continues(): void
    {
        $workspace = Workspace::factory()->create();
        $assignee = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();
        $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger',
                'collect' => ['core.task', ['assignee' => $assignee->id, 'title' => 'Ship it', 'fields' => [['name' => 'tracking', 'label' => 'Tracking number', 'type' => 'text', 'required' => true]]]]],
            ['start->collect'],
        ), $workspace));
        $assignment = Assignment::sole();

        $this->actingAs($assignee)->get(route('workspaces.inbox.show', [$workspace, $assignment]))
            ->assertInertia(fn (Assert $page) => $page->component('inbox/show')
                ->where('runLink.label', fn (string $label) => str_starts_with($label, 'Run #'))
                ->where('fields.0.name', 'tracking'));

        $this->actingAs($assignee)->post(route('workspaces.inbox.submit', [$workspace, $assignment]), ['values' => ['tracking' => '']])
            ->assertSessionHasErrors('values.tracking');

        $this->assertTrue($assignment->refresh()->isPending());

        $this->actingAs($assignee)->post(route('workspaces.inbox.submit', [$workspace, $assignment]), ['values' => ['tracking' => 'ZX-1']])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.variant', 'success');

        $this->assertSame(['values' => ['tracking' => 'ZX-1']], $assignment->refresh()->response);
        $this->assertSame(ExecutionStatus::Complete, $assignment->execution->status);
    }

    public function test_only_the_assignee_can_open_an_assignment_and_only_in_its_workspace(): void
    {
        $workspace = Workspace::factory()->create();
        $approver = User::factory()->orgMember()->create();
        $assignment = $this->startApproval($workspace, $approver);
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();
        $otherWorkspace = Workspace::factory()->create();
        $approver->workspaces()->attach($otherWorkspace, ['role' => WorkspaceRole::Guest->value]);

        $this->actingAs($admin)->get(route('workspaces.inbox.show', [$workspace, $assignment]))->assertForbidden();
        $this->actingAs($admin)->post(route('workspaces.inbox.approve', [$workspace, $assignment]))->assertForbidden();
        $this->actingAs($admin)->post(route('workspaces.inbox.reject', [$workspace, $assignment]))->assertForbidden();
        $this->actingAs($approver)->get(route('workspaces.inbox.show', [$otherWorkspace, $assignment]))->assertNotFound();
        $this->actingAs($approver)->post(route('workspaces.inbox.approve', [$otherWorkspace, $assignment]))->assertNotFound();
        $this->actingAs($approver)->get(route('workspaces.inbox.show', [$workspace, $assignment]))->assertOk();
        $this->assertTrue($assignment->refresh()->isPending());
    }

    public function test_approvals_and_tasks_in_the_inbox_say_whether_they_need_action_and_open_the_request(): void
    {
        $workspace = Workspace::factory()->create();
        $approver = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();
        $approval = $this->startApproval($workspace, $approver);
        $this->travel(1)->minute();
        $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'check' => ['core.task', ['assignee' => $approver->id, 'title' => 'Count the pallets']]],
            ['start->check'],
        ), $workspace));
        $task = Assignment::query()->where('title', 'Count the pallets')->sole();

        $badges = fn (array $expected) => $this->actingAs($approver)->get(route('inbox'))
            ->assertInertia(fn (Assert $page) => $page->component('inbox/index')
                ->has('items.data', 2)
                ->where('items.data.0.title', 'Task assigned: Count the pallets')
                ->where('items.data.0.badge.test', $expected[0][0])
                ->where('items.data.0.badge.label', $expected[0][1])
                ->where('items.data.1.title', 'Approval requested: Refund order 42')
                ->where('items.data.1.badge.test', $expected[1][0])
                ->where('items.data.1.badge.label', $expected[1][1]));

        $badges([['action-needed', 'Action needed'], ['action-needed', 'Action needed']]);

        $this->actingAs($approver)->post(route('inbox.open', $approver->notifications()->where('data->assignment_id', $approval->id)->sole()->id))
            ->assertRedirect(route('workspaces.inbox.show', [$workspace, $approval]));

        app(Assignments::class)->submit($task, $approver, []);
        app(Assignments::class)->approve($approval, $approver);

        $badges([['done', 'Done'], ['outcome', 'Approved']]);

        $approval->update(['status' => AssignmentStatus::Rejected]);
        $task->update(['status' => AssignmentStatus::Expired]);

        $badges([['outcome', 'Expired'], ['outcome', 'Rejected']]);
    }

    public function test_an_item_linking_to_another_host_opens_in_a_full_page_load(): void
    {
        $workspace = Workspace::factory()->create();
        $user = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();
        $user->notify(new WorkflowNotification('Deploy finished', 'All good.', 'https://elsewhere.example/runs/1', $workspace->id, ['database']));
        $version = app(HandleInertiaRequests::class)->version(request());

        $this->actingAs($user)->post(route('inbox.open', $user->notifications()->sole()->id), [], ['X-Inertia' => 'true', 'X-Inertia-Version' => $version])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', 'https://elsewhere.example/runs/1');

        $this->assertSame(0, $user->unreadNotifications()->count());
    }

    public function test_an_item_whose_link_is_not_a_web_address_opens_the_dashboard(): void
    {
        $workspace = Workspace::factory()->create();
        $user = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();
        $user->notify(new WorkflowNotification('Deploy finished', null, 'javascript://x%0Aalert(1)', $workspace->id, ['database']));
        $version = app(HandleInertiaRequests::class)->version(request());

        $this->actingAs($user)->post(route('inbox.open', $user->notifications()->sole()->id), [], ['X-Inertia' => 'true', 'X-Inertia-Version' => $version])
            ->assertRedirect(route('dashboard'));
    }

    public function test_opening_a_request_marks_its_inbox_item_read(): void
    {
        $workspace = Workspace::factory()->create();
        $approver = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();
        $assignment = $this->startApproval($workspace, $approver);

        $this->actingAs($approver)->get(route('workspaces.inbox.show', [$workspace, $assignment]))->assertOk();

        $this->assertSame(0, $approver->unreadNotifications()->count());
        $this->assertTrue($assignment->refresh()->isPending());
    }

    public function test_old_inbox_and_notifications_links_lead_to_the_inbox(): void
    {
        $workspace = Workspace::factory()->create();
        $user = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();

        $this->actingAs($user)->get(route('workspaces.inbox', $workspace))->assertRedirect(route('inbox'));
        $this->actingAs($user)->get(route('notifications'))->assertRedirect(route('inbox'));
    }

    public function test_an_approval_sent_to_several_people_shows_every_approver_and_where_it_stands(): void
    {
        $workspace = Workspace::factory()->create();
        [$ada, $grace, $linus] = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->count(3)->create();
        $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'approve' => ['core.approval', ['approvers' => [$ada->id, $grace->id, $linus->id], 'required_approvals' => 2, 'title' => 'Budget']]],
            ['start->approve'],
        ), $workspace));
        $request = fn (User $user) => Assignment::query()->where('assignee_id', $user->id)->sole();

        $this->actingAs($ada)->post(route('workspaces.inbox.approve', [$workspace, $request($ada)]), ['comment' => 'Looks fine'])
            ->assertSessionHasNoErrors();

        $this->actingAs($ada)->get(route('workspaces.inbox.show', [$workspace, $request($ada)]))
            ->assertInertia(fn (Assert $page) => $page->component('inbox/show')
                ->where('approval.summary', '1 of 2 approvals so far')
                ->where('approval.approvers.0', fn ($approver) => $approver['name'] === $ada->name && $approver['isYou'] && $approver['comment'] === 'Looks fine' && $approver['status']['label'] === 'Approved')
                ->where('approval.approvers.1', fn ($approver) => $approver['name'] === $grace->name && ! $approver['isYou'] && $approver['status']['label'] === 'Waiting')
                ->where('approval.approvers.2', fn ($approver) => $approver['name'] === $linus->name && $approver['status']['label'] === 'Waiting'));

        app(Assignments::class)->reject($request($grace), $grace, 'Too much');
        app(Assignments::class)->approve($request($linus), $linus);

        $this->actingAs($ada)->get(route('workspaces.inbox.show', [$workspace, $request($ada)]))
            ->assertInertia(fn (Assert $page) => $page->component('inbox/show')
                ->where('approval.summary', 'Approved: 2 of 2 needed')
                ->where('approval.approvers.0', fn ($approver) => $approver['name'] === $ada->name && $approver['status']['label'] === 'Approved')
                ->where('approval.approvers.1', fn ($approver) => $approver['name'] === $grace->name && $approver['comment'] === 'Too much' && $approver['status']['label'] === 'Rejected')
                ->where('approval.approvers.2', fn ($approver) => $approver['name'] === $linus->name && $approver['status']['label'] === 'Approved')
                ->where('answer', null));
    }

    public function test_an_approval_for_one_person_has_no_approvers_list(): void
    {
        $workspace = Workspace::factory()->create();
        $approver = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();
        $assignment = $this->startApproval($workspace, $approver);

        $this->actingAs($approver)->get(route('workspaces.inbox.show', [$workspace, $assignment]))
            ->assertInertia(fn (Assert $page) => $page->component('inbox/show')->where('approval', null));
    }

    public function test_once_an_approval_is_decided_the_requests_still_waiting_show_why_they_closed(): void
    {
        $workspace = Workspace::factory()->create();
        [$ada, $grace] = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->count(2)->create();
        $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'approve' => ['core.approval', ['approvers' => [$ada->id, $grace->id], 'required_approvals' => 1, 'title' => 'Budget']]],
            ['start->approve'],
        ), $workspace));

        app(Assignments::class)->approve(Assignment::query()->where('assignee_id', $ada->id)->sole(), $ada);
        $withdrawn = Assignment::query()->where('assignee_id', $grace->id)->sole();

        $this->actingAs($grace)->get(route('workspaces.inbox.show', [$workspace, $withdrawn]))
            ->assertInertia(fn (Assert $page) => $page->component('inbox/show')
                ->where('approval.summary', 'Approved: 1 of 1 needed')
                ->where('approval.approvers.0', fn ($approver) => $approver['name'] === $ada->name && $approver['status']['label'] === 'Approved')
                ->where('approval.approvers.1', fn ($approver) => $approver['name'] === $grace->name && $approver['isYou'] && $approver['status']['label'] === 'Withdrawn')
                ->where('assignment.pending', false));

        $this->actingAs($grace)->post(route('workspaces.inbox.approve', [$workspace, $withdrawn]))
            ->assertSessionHasErrors('assignment');
    }
}
