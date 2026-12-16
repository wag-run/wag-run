<?php

namespace App\Http\Controllers\Inbox;

use App\Enums\AssignmentType;
use App\Events\InboxChanged;
use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Models\Execution;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\AssignmentNotification;
use App\Services\Assignments;
use App\Services\WorkflowFiles;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * An approval or task in the inbox, answered by its assignee: approve or
 * reject with an optional comment, or fill in the task's form. Opening it
 * marks its inbox item read.
 */
class AssignmentController extends Controller
{
    public function show(Request $request, Workspace $workspace, Assignment $assignment, Assignments $assignments): Response
    {
        $user = $request->user();
        abort_unless($assignment->assignee_id === $user->id, 403);

        $user->unreadNotifications()
            ->where('type', AssignmentNotification::class)
            ->where('data->assignment_id', $assignment->id)
            ->update(['read_at' => now()]);
        InboxChanged::for($user);

        $fields = self::fields($assignment);
        $approval = $this->approval($assignment, $assignments);

        return Inertia::render('inbox/show', [
            'title' => $assignment->title,
            'assignment' => [
                'title' => $assignment->title,
                'type' => $assignment->type->value,
                'typeLabel' => $assignment->type->label(),
                'workflowName' => $assignment->execution->workflow->name,
                'status' => ['label' => $assignment->status->label(), 'color' => $assignment->status->color()],
                'message' => $assignment->message,
                'pending' => $assignment->isPending(),
                'dueAt' => $assignment->due_at ? __('inbox.show.respond_by_time_relative_with', [
                    'time' => $assignment->due_at->toDayDateTimeString(),
                    'relative' => $assignment->due_at->diffForHumans(parts: 2),
                ]) : null,
            ],
            'runLink' => $user->can('view-executions', $workspace) ? [
                'label' => __('common.run_number', ['id' => Execution::reference($assignment->execution_id)]),
                'url' => route('workspaces.executions.show', [$workspace, $assignment->execution_id]),
            ] : null,
            'fields' => $fields,
            'approval' => $approval ? [
                'summary' => $this->summary($approval),
                'approvers' => $approval['approvers']->map(fn (Assignment $approver): array => [
                    'id' => $approver->id,
                    'name' => $approver->assignee?->name ?? __('inbox.show.deleted_user'),
                    'isYou' => $approver->is($assignment),
                    'comment' => $approver->response['comment'] ?? null,
                    'responded' => $approver->responded_at?->diffForHumans(),
                    'status' => $approver->isPending()
                        ? ['label' => __('common.waiting'), 'color' => 'amber']
                        : ['label' => $approver->status->label(), 'color' => $approver->status->color()],
                ])->values()->all(),
            ] : null,
            'answer' => ! $assignment->isPending() && $assignment->response && ! $approval ? [
                'by' => $assignment->responder
                    ? __('inbox.show.answered_by_name_time', ['name' => $assignment->responder->name, 'time' => $assignment->responded_at?->diffForHumans()])
                    : __('inbox.show.answered_time', ['time' => $assignment->responded_at?->diffForHumans()]),
                'comment' => $assignment->response['comment'] ?? null,
                'values' => collect($assignment->response['values'] ?? [])->map(fn (mixed $value, string $key): array => [
                    'key' => $key,
                    'label' => collect($fields)->firstWhere('name', $key)['label'] ?? $key,
                    'value' => self::displayValue($value),
                ])->values()->all(),
            ] : null,
            'urls' => [
                'inbox' => route('inbox'),
                'approve' => route('workspaces.inbox.approve', [$workspace, $assignment]),
                'reject' => route('workspaces.inbox.reject', [$workspace, $assignment]),
                'submit' => route('workspaces.inbox.submit', [$workspace, $assignment]),
            ],
        ]);
    }

    public function approve(Request $request, Workspace $workspace, Assignment $assignment, Assignments $assignments): RedirectResponse
    {
        return $this->respond($request, $assignment, fn () => $assignments->approve($assignment, $request->user(), $request->string('comment')->toString() ?: null), __('inbox.show.approved_the_workflow_continues'));
    }

    public function reject(Request $request, Workspace $workspace, Assignment $assignment, Assignments $assignments): RedirectResponse
    {
        return $this->respond($request, $assignment, fn () => $assignments->reject($assignment, $request->user(), $request->string('comment')->toString() ?: null), __('inbox.show.rejected_the_workflow_continues_down'));
    }

    public function submit(Request $request, Workspace $workspace, Assignment $assignment, Assignments $assignments): RedirectResponse
    {
        return $this->respond($request, $assignment, fn () => self::submitValues($assignments, $assignment, $request->user(), (array) ($request->all()['values'] ?? [])), __('inbox.show.submitted_the_workflow_continues'));
    }

    /**
     * Submit a task's form, with its validation errors under "values.<name>"
     * as the page's fields read them.
     *
     * @param  array<string, mixed>  $values
     */
    public static function submitValues(Assignments $assignments, Assignment $assignment, User $user, array $values): void
    {
        try {
            $assignments->submit($assignment, $user, $values);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $key) => [$key === 'assignment' ? 'assignment' : "values.{$key}" => $messages])
                ->all());
        }
    }

    /**
     * The fields of a task's form that have a name.
     *
     * @return list<array<string, mixed>>
     */
    public static function fields(Assignment $assignment): array
    {
        return array_values(array_filter($assignment->fields ?? [], fn (mixed $field) => is_array($field) && filled($field['name'] ?? null)));
    }

    protected function respond(Request $request, Assignment $assignment, callable $callback, string $message): RedirectResponse
    {
        abort_unless($assignment->assignee_id === $request->user()->id, 403);

        $callback();

        Inertia::flash('toast', ['text' => $message, 'variant' => 'success']);

        return back();
    }

    /**
     * Everyone an approval went to and where it stands, when it went to
     * more than one person.
     *
     * @return array{approvers: Collection<int, Assignment>, required: int, approvals: int, rejections: int, decision: 'approved'|'rejected'|null}|null
     */
    protected function approval(Assignment $assignment, Assignments $assignments): ?array
    {
        if ($assignment->type !== AssignmentType::Approval || ! $assignment->step) {
            return null;
        }

        $progress = $assignments->approvalProgress($assignment->step);

        return $progress['approvers']->count() > 1 ? $progress : null;
    }

    /**
     * @param  array{approvers: Collection<int, Assignment>, required: int, approvals: int, decision: 'approved'|'rejected'|null}  $approval
     */
    protected function summary(array $approval): ?string
    {
        return match (true) {
            $approval['decision'] === 'approved' => __('inbox.show.summary_approved', ['approvals' => $approval['approvals'], 'required' => $approval['required']]),
            $approval['decision'] === 'rejected' => __('inbox.show.summary_rejected', ['required' => $approval['required']]),
            $approval['approvers']->contains(fn (Assignment $approver) => $approver->isPending()) => trans_choice('inbox.show.summary_waiting', $approval['required'], ['approvals' => $approval['approvals'], 'required' => $approval['required']]),
            default => null,
        };
    }

    /**
     * A submitted value as the page shows it: a file by its name, a
     * checkbox as yes or no, and anything else structured as JSON.
     */
    protected static function displayValue(mixed $value): string
    {
        return match (true) {
            WorkflowFiles::isReference($value) => $value['name'],
            is_bool($value) => $value ? __('common.yes') : __('common.no'),
            is_array($value) => (string) json_encode($value),
            default => (string) $value,
        };
    }
}
