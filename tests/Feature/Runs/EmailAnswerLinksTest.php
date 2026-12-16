<?php

namespace Tests\Feature\Runs;

use App\Enums\AssignmentStatus;
use App\Enums\ExecutionStatus;
use App\Models\Assignment;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\AssignmentNotification;
use App\Services\Assignments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Drawer\Utils;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class EmailAnswerLinksTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    private function startApproval(User $approver): Assignment
    {
        $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger',
                'approve' => ['core.approval', ['approvers' => [$approver->id], 'title' => 'Refund order 42', 'message' => 'For Acme']],
                'refund' => ['core.compose', ['template' => 'refunded']],
                'decline' => ['core.compose', ['template' => 'declined']]],
            ['start->approve', 'approve:approved->refund', 'approve:rejected->decline'],
        ), Workspace::factory()->create()));

        return Assignment::query()->where('title', 'Refund order 42')->where('status', AssignmentStatus::Pending)->sole();
    }

    /**
     * Press Approve, Reject, or Submit on the form a link opened, as a browser
     * would: with the page's own Livewire snapshot, and no session.
     *
     * @param  array<string, mixed>  $values  a task's form values
     */
    private function pressButton(TestResponse $page, string $button, string $comment = '', array $values = []): TestResponse
    {
        return $this->postJson(app('livewire')->getUpdateUri(), ['components' => [[
            'snapshot' => json_encode(Utils::extractAttributeDataFromHtml($page->getContent(), 'wire:snapshot')),
            'updates' => ['comment' => $comment, ...collect($values)->mapWithKeys(fn (mixed $value, string $name) => ["values.{$name}" => $value])],
            'calls' => [['path' => '', 'method' => $button, 'params' => []]],
        ]]], ['X-Livewire' => 'true']);
    }

    public function test_the_approval_email_has_approve_and_reject_buttons_that_need_no_sign_in(): void
    {
        $this->freezeTime();
        $approver = User::factory()->orgMember()->create();
        $assignment = $this->startApproval($approver);

        $html = (string) (new AssignmentNotification($assignment, ['mail']))->toMail($approver)->render();

        $this->assertStringContainsString('href="'.e(AssignmentNotification::respondUrl($assignment, 'approve')).'"', $html);
        $this->assertStringContainsString('href="'.e(AssignmentNotification::respondUrl($assignment, 'reject')).'"', $html);
        $this->assertStringContainsString('href="'.route('workspaces.inbox.show', [$assignment->workspace, $assignment]).'"', $html);
        $this->assertStringContainsString('For Acme', $html);
    }

    public function test_opening_the_approve_link_changes_nothing_and_its_form_approves_as_the_assignee(): void
    {
        $approver = User::factory()->orgMember()->create();
        $assignment = $this->startApproval($approver);

        $page = $this->get(AssignmentNotification::respondUrl($assignment, 'approve'))
            ->assertOk()
            ->assertSee('Refund order 42')
            ->assertSee('For Acme')
            ->assertSee("You are answering as {$approver->name}.");

        $this->assertGuest();
        $this->assertTrue($assignment->refresh()->isPending());

        $this->pressButton($page, 'approve', 'Fine by me')->assertOk()->assertSee('Approved. The workflow continues.');

        $assignment->refresh();
        $this->assertSame(AssignmentStatus::Approved, $assignment->status);
        $this->assertSame('Fine by me', $assignment->response['comment']);
        $this->assertSame($approver->id, $assignment->responded_by);
        $this->assertSame(ExecutionStatus::Complete, $assignment->execution->status);
        $this->assertSame('refunded', $this->stepFor($assignment->execution, 'refund')->output['value']);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'approval.answered_from_email',
            'user_id' => $approver->id,
            'workspace_id' => $assignment->workspace_id,
            'subject_id' => $assignment->id,
            'subject_label' => 'Refund order 42',
            'metadata' => json_encode(['decision' => 'approved']),
        ]);
    }

    public function test_the_form_a_link_opens_can_give_the_other_answer(): void
    {
        $approver = User::factory()->orgMember()->create();
        $assignment = $this->startApproval($approver);

        $page = $this->get(AssignmentNotification::respondUrl($assignment, 'approve'))
            ->assertSee('data-test="approve-button"', false)
            ->assertSee('data-test="reject-button"', false);

        $this->pressButton($page, 'reject')->assertOk()->assertSee('Rejected. The workflow continues down its rejected path.');

        $this->assertSame(AssignmentStatus::Rejected, $assignment->refresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'approval.answered_from_email', 'metadata' => json_encode(['decision' => 'rejected'])]);
    }

    public function test_a_link_expires_after_seven_days(): void
    {
        $approver = User::factory()->orgMember()->create();
        $assignment = $this->startApproval($approver);
        $url = AssignmentNotification::respondUrl($assignment, 'approve');

        $this->travel(7)->days();
        $this->travel(-1)->minutes();
        $page = $this->get($url)->assertSee('data-test="approve-button"', false);

        $this->travel(2)->minutes();
        $this->get($url)->assertSee('This link doesn\'t work')->assertDontSee('Refund order 42');
        $this->pressButton($page, 'approve')->assertForbidden();
        $this->assertTrue($assignment->refresh()->isPending());
    }

    public function test_an_organization_can_turn_the_links_off(): void
    {
        $approver = User::factory()->orgMember()->create();
        $assignment = $this->startApproval($approver);
        $url = AssignmentNotification::respondUrl($assignment, 'approve');
        $page = $this->get($url);

        $admin = User::factory()->orgAdmin()->create();
        $this->actingAs($admin)->get(route('admin.settings'))
            ->assertInertia(fn (Assert $page) => $page->where('settings.emailAnswerLinks', true));
        $this->actingAs($admin)->put(route('admin.settings.update'), [
            'name' => $admin->currentOrganization->name,
            'defaultRetentionDays' => 30,
            'allowAccountDeletion' => true,
            'firstWorkspaces' => true,
            'emailAnswerLinks' => false,
            'maxChainDepth' => 10,
            'maxRunsPerMinute' => 60,
        ])->assertSessionHasNoErrors();
        auth()->logout();

        $mail = (new AssignmentNotification($assignment->fresh(), ['mail']))->toMail($approver);

        $this->assertSame('Review and respond', $mail->actionText);
        $this->assertSame(route('workspaces.inbox.show', [$assignment->workspace, $assignment]), $mail->actionUrl);
        $this->assertStringNotContainsString('signature=', (string) $mail->render());

        $task = $this->startTask($approver);
        $taskMail = (new AssignmentNotification($task, ['mail']))->toMail($approver);

        $this->assertSame(route('workspaces.inbox.show', [$task->workspace, $task]), $taskMail->actionUrl);
        $this->get(AssignmentNotification::respondUrl($task))->assertSee('This link doesn\'t work')->assertDontSee('Ship order 42');
        $this->get($url)->assertSee('This link doesn\'t work')->assertDontSee('Refund order 42');
        $this->pressButton($page, 'approve')->assertForbidden();
        $this->assertTrue($assignment->refresh()->isPending());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'approval.answered_from_email']);
    }

    public function test_the_reject_link_rejects(): void
    {
        $approver = User::factory()->orgMember()->create();
        $assignment = $this->startApproval($approver);

        $this->pressButton($this->get(AssignmentNotification::respondUrl($assignment, 'reject'))->assertOk(), 'reject')
            ->assertOk()
            ->assertSee('Rejected. The workflow continues down its rejected path.');

        $assignment->refresh();
        $this->assertSame(AssignmentStatus::Rejected, $assignment->status);
        $this->assertNull($assignment->response['comment']);
        $this->assertSame('declined', $this->stepFor($assignment->execution, 'decline')->output['value']);
    }

    public function test_a_link_that_is_unsigned_or_changed_shows_nothing_and_answers_nothing(): void
    {
        $approver = User::factory()->orgMember()->create();
        $assignment = $this->startApproval($approver);
        $rejectWithApproveSignature = str_replace('/reject?', '/approve?', AssignmentNotification::respondUrl($assignment, 'reject'));

        foreach ([route('approvals.respond', [$assignment, 'approve']), $rejectWithApproveSignature] as $url) {
            $page = $this->get($url)->assertOk()->assertSee('This link doesn\'t work')->assertDontSee('Refund order 42');

            $this->pressButton($page, 'approve')->assertForbidden();
        }

        $this->get(url("approvals/{$assignment->id}/other"))->assertNotFound();
        $this->assertTrue($assignment->refresh()->isPending());
    }

    public function test_a_link_stops_working_once_the_request_is_answered_or_the_assignee_is_deactivated(): void
    {
        $approver = User::factory()->orgMember()->create();
        $assignment = $this->startApproval($approver);
        $open = $this->get(AssignmentNotification::respondUrl($assignment, 'reject'));

        app(Assignments::class)->approve($assignment, $approver);

        $this->pressButton($open, 'reject')->assertOk()->assertSee('Already approved.');
        $this->get(AssignmentNotification::respondUrl($assignment, 'reject'))
            ->assertSee('Already approved.')
            ->assertDontSee('data-test="reject-button"', false);
        $this->assertSame(AssignmentStatus::Approved, $assignment->refresh()->status);

        $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'approve' => ['core.approval', ['approvers' => [$approver->id], 'title' => 'Refund order 43']]],
            ['start->approve'],
        )));
        $other = Assignment::query()->where('title', 'Refund order 43')->sole();
        $approver->organizations()->updateExistingPivot($this->organization()->id, ['deactivated_at' => now()]);

        $this->get(AssignmentNotification::respondUrl($other, 'approve'))->assertSee('This link doesn\'t work');
    }

    public function test_a_link_to_a_settled_request_says_how_it_was_settled(): void
    {
        $approver = User::factory()->orgMember()->create();
        $other = User::factory()->orgMember()->create();
        $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'approve' => ['core.approval', ['approvers' => [$approver->id, $other->id], 'title' => 'Refund order 44']]],
            ['start->approve'],
        )));
        $mine = Assignment::query()->where('assignee_id', $approver->id)->sole();
        $theirs = Assignment::query()->where('assignee_id', $other->id)->sole();

        app(Assignments::class)->approve($theirs, $other);

        $this->assertSame(AssignmentStatus::Cancelled, $mine->refresh()->status);
        $this->get(AssignmentNotification::respondUrl($mine, 'approve'))->assertSee('Already approved.');

        $rejected = $this->startApproval($approver);
        app(Assignments::class)->reject($rejected, $approver);
        $this->get(AssignmentNotification::respondUrl($rejected, 'approve'))->assertSee('Already rejected.');

        $task = $this->startTask($approver);
        $open = $this->get(AssignmentNotification::respondUrl($task));
        app(Assignments::class)->submit($task, $approver, ['tracking' => 'ZX-1']);
        $this->pressButton($open, 'submit', values: ['tracking' => 'ZX-2'])->assertOk()->assertSee('Task completed.');
        $this->assertSame('ZX-1', $task->refresh()->response['values']['tracking']);

        $task->update(['status' => AssignmentStatus::Expired]);
        $this->get(AssignmentNotification::respondUrl($task))->assertSee('This request expired before it was answered.');

        $withdrawn = $this->startApproval($approver);
        app(Assignments::class)->cancelFor($withdrawn->execution);
        $this->get(AssignmentNotification::respondUrl($withdrawn, 'approve'))->assertSee('This request was withdrawn and no longer needs an answer.');
    }

    private function startTask(User $assignee): Assignment
    {
        $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger',
                'collect' => ['core.task', ['assignee' => $assignee->id, 'title' => 'Ship order 42', 'instructions' => 'Pack it today', 'fields' => [
                    ['name' => 'tracking', 'label' => 'Tracking number', 'type' => 'text', 'required' => true],
                    ['name' => 'boxes', 'label' => 'Boxes', 'type' => 'number'],
                ]]]],
            ['start->collect'],
        ), Workspace::factory()->create()));

        return Assignment::query()->where('title', 'Ship order 42')->sole();
    }

    public function test_the_task_email_opens_its_form_without_a_sign_in_and_submits_as_the_assignee(): void
    {
        $assignee = User::factory()->orgMember()->create();
        $task = $this->startTask($assignee);

        $mail = (new AssignmentNotification($task, ['mail']))->toMail($assignee);

        $this->assertSame('Open task', $mail->actionText);
        $this->assertSame(AssignmentNotification::respondUrl($task), $mail->actionUrl);
        $this->assertStringContainsString('href="'.route('workspaces.inbox.show', [$task->workspace, $task]).'"', (string) $mail->render());

        $page = $this->get($mail->actionUrl)
            ->assertOk()
            ->assertSee('Ship order 42')
            ->assertSee('Pack it today')
            ->assertSee('Tracking number')
            ->assertSee("You are answering as {$assignee->name}.");

        $this->assertGuest();
        $this->pressButton($page, 'submit')->assertOk()->assertSee('The tracking field is required.');
        $this->assertTrue($task->refresh()->isPending());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'task.answered_from_email']);

        $this->pressButton($page, 'submit', values: ['tracking' => 'ZX-1', 'boxes' => '2'])
            ->assertOk()
            ->assertSee('Submitted. The workflow continues.');

        $task->refresh();
        $this->assertSame(AssignmentStatus::Submitted, $task->status);
        $this->assertSame(['values' => ['tracking' => 'ZX-1', 'boxes' => 2]], $task->response);
        $this->assertSame($assignee->id, $task->responded_by);
        $this->assertSame(ExecutionStatus::Complete, $task->execution->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'task.answered_from_email', 'user_id' => $assignee->id, 'subject_id' => $task->id, 'metadata' => null]);
    }

    public function test_a_link_only_answers_the_kind_of_request_it_was_made_for(): void
    {
        $assignee = User::factory()->orgMember()->create();
        $task = $this->startTask($assignee);
        $expires = now()->addDays(7);

        $page = $this->get(URL::temporarySignedRoute('approvals.respond', $expires, ['assignment' => $task, 'decision' => 'approve']))
            ->assertSee('This link doesn\'t work')
            ->assertDontSee('Ship order 42');
        $this->pressButton($page, 'approve')->assertForbidden();

        $task->delete();
        $approval = $this->startApproval($assignee);

        $this->get(URL::temporarySignedRoute('tasks.respond', $expires, ['assignment' => $approval]))
            ->assertSee('This link doesn\'t work')
            ->assertDontSee('Refund order 42');
        $this->assertTrue($approval->refresh()->isPending());
    }
}
