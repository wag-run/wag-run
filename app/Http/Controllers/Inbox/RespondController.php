<?php

namespace App\Http\Controllers\Inbox;

use App\Enums\AssignmentStatus;
use App\Enums\AssignmentType;
use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Services\Assignments;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The form behind the buttons of an approval's or task's email. The link's
 * signature stands in for a sign-in: whoever holds it answers as the
 * assignee. Opening the link changes nothing; only the form's buttons do,
 * and an approval can be given either answer whichever link was opened.
 * The form posts back to the same signed link, so each answer checks the
 * signature, and that it hasn't expired, again.
 */
class RespondController extends Controller
{
    public function showApproval(Request $request, string $assignment, string $decision, Assignments $assignments): Response
    {
        return $this->render($request, $this->assignment($request, $assignment, AssignmentType::Approval), $decision, $assignments);
    }

    public function showTask(Request $request, string $assignment, Assignments $assignments): Response
    {
        return $this->render($request, $this->assignment($request, $assignment, AssignmentType::Task), '', $assignments);
    }

    public function answer(Request $request, string $assignment, string $decision, Assignments $assignments): RedirectResponse
    {
        $answer = $request->input('answer') === 'reject' ? 'reject' : 'approve';
        $comment = $request->string('comment')->toString() ?: null;

        return $this->respond($request, $this->assignment($request, $assignment, AssignmentType::Approval), $answer, fn (Assignment $assignment) => $answer === 'approve'
            ? $assignments->approve($assignment, $assignment->assignee, $comment)
            : $assignments->reject($assignment, $assignment->assignee, $comment));
    }

    public function submit(Request $request, string $assignment, Assignments $assignments): RedirectResponse
    {
        return $this->respond($request, $this->assignment($request, $assignment, AssignmentType::Task), 'submit', fn (Assignment $assignment) => AssignmentController::submitValues(
            $assignments, $assignment, $assignment->assignee, (array) ($request->all()['values'] ?? []),
        ));
    }

    /**
     * Give an answer as the assignee and record in the audit log that it
     * came from the email.
     *
     * @param  'approve'|'reject'|'submit'  $answer
     * @param  callable(Assignment): void  $callback
     */
    protected function respond(Request $request, ?Assignment $assignment, string $answer, callable $callback): RedirectResponse
    {
        abort_unless($assignment, 403);

        $callback($assignment);

        Audit::record(
            $assignment->type->value.'.answered_from_email',
            $assignment,
            $assignment->workspace,
            $assignment->type === AssignmentType::Approval ? ['decision' => $assignment->status->value] : [],
            $assignment->title,
            $assignment->assignee,
        );

        Inertia::flash('responded', $answer);

        return redirect()->to($request->fullUrl());
    }

    /**
     * The approval or task the link is for, when the link is genuine, its
     * organization allows answering from the email, and its assignee could
     * still answer it from their inbox. An approval's link names an answer
     * and a task's doesn't.
     */
    protected function assignment(Request $request, string $id, AssignmentType $type): ?Assignment
    {
        if (! $request->hasValidSignature()) {
            return null;
        }

        $assignment = Assignment::query()
            ->with(['assignee', 'workspace.organization', 'execution.workflow'])
            ->where('type', $type)
            ->find($id);

        $assignee = $assignment?->assignee;

        if (! $assignment?->workspace->organization->email_answer_links) {
            return null;
        }

        if (! $assignee || ! $assignee->isActiveIn($assignment->workspace->organization_id) || ! $assignee->roleIn($assignment->workspace)) {
            return null;
        }

        return $assignment;
    }

    protected function render(Request $request, ?Assignment $assignment, string $decision, Assignments $assignments): Response
    {
        if (! $assignment) {
            return Inertia::render('public/respond', [
                'title' => __('inbox.respond.title'),
                'assignment' => null,
                'loginUrl' => route('inbox'),
            ]);
        }

        return Inertia::render('public/respond', [
            'title' => $assignment->title,
            'assignment' => [
                'title' => $assignment->title,
                'description' => __('notifications.assignment.workflow_in_workspace', ['workflow' => $assignment->execution->workflow->name, 'workspace' => $assignment->workspace->name]),
                'type' => $assignment->type->value,
                'message' => $assignment->message,
                'pending' => $assignment->isPending(),
                'outcome' => $assignment->isPending() ? null : $this->outcome($assignment, $assignments),
                'answeringAs' => trim(__('inbox.respond.responding_as', ['name' => $assignment->assignee->name]).' '.($assignment->due_at
                    ? __('notifications.assignment.respond_by', ['time' => $assignment->due_at->toDayDateTimeString()])
                    : '')),
            ],
            'decision' => $decision,
            'fields' => AssignmentController::fields($assignment),
            'urls' => [
                'answer' => $request->fullUrl(),
                'inApp' => route('workspaces.inbox.show', [$assignment->workspace, $assignment]),
            ],
        ]);
    }

    /**
     * How a request that no longer waits was settled: 'approved', 'rejected',
     * 'submitted', 'expired', or 'withdrawn'. An approval withdrawn because
     * the other approvers decided it reads as their decision.
     */
    protected function outcome(Assignment $assignment, Assignments $assignments): string
    {
        if ($assignment->status === AssignmentStatus::Cancelled && $assignment->type === AssignmentType::Approval && $assignment->step) {
            return $assignments->approvalProgress($assignment->step)['decision'] ?? 'withdrawn';
        }

        return $assignment->status === AssignmentStatus::Cancelled ? 'withdrawn' : $assignment->status->value;
    }
}
