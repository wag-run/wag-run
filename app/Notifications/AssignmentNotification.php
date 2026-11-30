<?php

namespace App\Notifications;

use App\Enums\AssignmentType;
use App\Models\Assignment;
use App\Services\Mailers;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * Tells an assignee that an approval or task is waiting on them: in the
 * app, by email, or both, as the assignee has chosen. The email's buttons
 * answer an approval or open a task's form without signing in, unless the
 * organization has turned that off.
 */
class AssignmentNotification extends Notification
{
    /**
     * How many days the email's links that need no sign-in work.
     */
    public const LINK_DAYS = 7;

    /**
     * @param  list<string>  $channels
     */
    public function __construct(
        public Assignment $assignment,
        public array $channels = ['database'],
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $this->channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $assignment = $this->assignment;
        $approval = $assignment->type === AssignmentType::Approval;

        $message = (new MailMessage)
            ->mailer(app(Mailers::class)->forOrganization($this->assignment->workspace->organization))
            ->subject($this->title())
            ->line(__('notifications.assignment.workflow_in_workspace_is_waiting', [
                'workflow' => $assignment->execution->workflow->name,
                'workspace' => $assignment->workspace->name,
            ]));

        foreach (preg_split('/\R{2,}/', (string) $assignment->message) ?: [] as $paragraph) {
            if (trim($paragraph) !== '') {
                $message->line($paragraph);
            }
        }

        if ($assignment->due_at) {
            $message->line(__('notifications.assignment.respond_by', ['time' => $assignment->due_at->toDayDateTimeString()]));
        }

        if (! $assignment->workspace->organization->email_answer_links) {
            return $message->action($approval ? __('notifications.assignment.review_and_respond') : __('notifications.assignment.open_task'), $this->url());
        }

        if (! $approval) {
            return $message
                ->action(__('notifications.assignment.open_task'), static::respondUrl($assignment))
                ->line(__('notifications.assignment.button_works_without_signing_in', ['days' => static::LINK_DAYS]))
                ->line(__('notifications.assignment.or_review_the_full_request', ['url' => $this->url(), 'app' => config('app.name')]));
        }

        return $message->markdown('mail.approval-request', [
            'approveUrl' => static::respondUrl($assignment, 'approve'),
            'rejectUrl' => static::respondUrl($assignment, 'reject'),
            'reviewUrl' => $this->url(),
        ]);
    }

    /**
     * A signed link to the form that answers an approval or task as its
     * assignee, with no sign-in. It works while the request waits, for
     * {@see self::LINK_DAYS} days.
     *
     * @param  'approve'|'reject'|null  $decision  the answer an approval's form opens on
     */
    public static function respondUrl(Assignment $assignment, ?string $decision = null): string
    {
        $expires = now()->addDays(static::LINK_DAYS);

        return $assignment->type === AssignmentType::Approval
            ? URL::temporarySignedRoute('approvals.respond', $expires, ['assignment' => $assignment, 'decision' => $decision ?? 'approve'])
            : URL::temporarySignedRoute('tasks.respond', $expires, ['assignment' => $assignment]);
    }

    /**
     * @return array{title: string, body: string, url: string, icon: string, workspace_id: int, assignment_id: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->title(),
            'body' => __('notifications.assignment.workflow_in_workspace', ['workflow' => $this->assignment->execution->workflow->name, 'workspace' => $this->assignment->workspace->name]),
            'url' => $this->url(),
            'icon' => $this->assignment->type === AssignmentType::Approval ? 'check-badge' : 'clipboard-document-check',
            'workspace_id' => $this->assignment->workspace_id,
            'assignment_id' => $this->assignment->id,
        ];
    }

    protected function title(): string
    {
        return $this->assignment->type === AssignmentType::Approval
            ? __('notifications.assignment.approval_requested_title', ['title' => $this->assignment->title])
            : __('notifications.assignment.task_assigned_title', ['title' => $this->assignment->title]);
    }

    protected function url(): string
    {
        return route('workspaces.inbox.show', [$this->assignment->workspace, $this->assignment]);
    }
}
