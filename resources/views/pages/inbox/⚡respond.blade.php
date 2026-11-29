<?php

use App\Enums\AssignmentStatus;
use App\Enums\AssignmentType;
use App\Models\Assignment;
use App\Services\Assignments;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * The form behind the buttons of an approval's or task's email. The link's
 * signature stands in for a sign-in: whoever holds it answers as the
 * assignee. Opening the link changes nothing; only the form's buttons do, and
 * an approval can be given either answer whichever link was opened.
 */
new #[Layout('layouts::auth')] class extends Component {
    use WithFileUploads;

    #[Locked]
    public string $assignmentId = '';

    #[Locked]
    public string $decision = '';

    #[Locked]
    public bool $hasValidSignature = false;

    /**
     * When the link expires, as a Unix timestamp. A form opened before then
     * stops answering once it has passed.
     */
    #[Locked]
    public int $expiresAt = 0;

    public string $comment = '';

    /**
     * @var array<string, mixed>
     */
    public array $values = [];

    /**
     * The answer just given from this form: 'approve', 'reject', or 'submit'.
     */
    public ?string $responded = null;

    public function mount(Request $request, string $assignment, string $decision = ''): void
    {
        $this->assignmentId = $assignment;
        $this->decision = $decision;
        $this->hasValidSignature = $request->hasValidSignature();
        $this->expiresAt = (int) $request->query('expires');

        foreach ($this->fields as $field) {
            $this->values[$field['name']] = ($field['type'] ?? 'text') === 'checkbox' ? false : null;
        }
    }

    /**
     * The approval or task the link is for, when the link is genuine, its
     * organization allows answering from the email, and its assignee could
     * still answer it from their inbox. An approval's link names an answer
     * and a task's doesn't.
     */
    #[Computed]
    public function assignment(): ?Assignment
    {
        if (! $this->hasValidSignature || now()->getTimestamp() > $this->expiresAt) {
            return null;
        }

        $assignment = Assignment::query()
            ->with(['assignee', 'workspace.organization', 'execution.workflow'])
            ->where('type', $this->decision === '' ? AssignmentType::Task : AssignmentType::Approval)
            ->find($this->assignmentId);

        $assignee = $assignment?->assignee;

        if (! $assignment?->workspace->organization->email_answer_links) {
            return null;
        }

        if (! $assignee || ! $assignee->isActiveIn($assignment->workspace->organization_id) || ! $assignee->roleIn($assignment->workspace)) {
            return null;
        }

        return $assignment;
    }

    /**
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function fields(): array
    {
        return array_values(array_filter($this->assignment?->fields ?? [], fn (mixed $field) => is_array($field) && filled($field['name'] ?? null)));
    }

    /**
     * How a request that no longer waits was settled: 'approved', 'rejected',
     * 'submitted', 'expired', or 'withdrawn'. An approval withdrawn because
     * the other approvers decided it reads as their decision.
     */
    #[Computed]
    public function outcome(): string
    {
        $assignment = $this->assignment;

        if ($assignment->status === AssignmentStatus::Cancelled && $assignment->type === AssignmentType::Approval && $assignment->step) {
            return app(Assignments::class)->approvalProgress($assignment->step)['decision'] ?? 'withdrawn';
        }

        return $assignment->status === AssignmentStatus::Cancelled ? 'withdrawn' : $assignment->status->value;
    }

    public function approve(Assignments $assignments): void
    {
        $this->respond('approve', fn (Assignment $assignment) => $assignments->approve($assignment, $assignment->assignee, $this->comment ?: null));
    }

    public function reject(Assignments $assignments): void
    {
        $this->respond('reject', fn (Assignment $assignment) => $assignments->reject($assignment, $assignment->assignee, $this->comment ?: null));
    }

    public function submit(Assignments $assignments): void
    {
        $this->respond('submit', function (Assignment $assignment) use ($assignments) {
            try {
                $assignments->submit($assignment, $assignment->assignee, $this->values);
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages(collect($exception->errors())
                    ->mapWithKeys(fn (array $messages, string $key) => [$key === 'assignment' ? 'assignment' : "values.{$key}" => $messages])
                    ->all());
            }
        });
    }

    /**
     * Give an answer as the assignee and record in the audit log that it
     * came from the email.
     *
     * @param  'approve'|'reject'|'submit'  $answer
     * @param  callable(Assignment): void  $callback
     */
    protected function respond(string $answer, callable $callback): void
    {
        abort_unless($assignment = $this->assignment, 403);
        $this->resetValidation();

        $callback($assignment);

        Audit::record(
            $assignment->type->value.'.answered_from_email',
            $assignment,
            $assignment->workspace,
            $assignment->type === AssignmentType::Approval ? ['decision' => $assignment->status->value] : [],
            $assignment->title,
            $assignment->assignee,
        );

        $this->responded = $answer;
    }

    public function render()
    {
        return $this->view()->title($this->assignment?->title ?? __('inbox.respond.title'));
    }
}; ?>

<div class="flex flex-col gap-6">
    @php($assignment = $this->assignment)

    @if (! $assignment)
        <x-auth-header :title="__('inbox.respond.link_does_not_work')" :description="__('inbox.respond.link_does_not_work_description')" />
        <flux:button :href="route('inbox')" variant="primary" data-test="respond-sign-in">{{ __('common.log_in') }}</flux:button>
    @else
        <x-auth-header
            :title="$assignment->title"
            :description="__('notifications.assignment.workflow_in_workspace', ['workflow' => $assignment->execution->workflow->name, 'workspace' => $assignment->workspace->name])"
        />

        @if ($responded)
            <flux:callout icon="check-circle" variant="success" data-test="respond-done">
                {{ match ($responded) { 'approve' => __('inbox.show.approved_the_workflow_continues'), 'reject' => __('inbox.show.rejected_the_workflow_continues_down'), default => __('inbox.show.submitted_the_workflow_continues') } }}
            </flux:callout>
        @elseif (! $assignment->isPending())
            @if (in_array($this->outcome, ['approved', 'submitted'], true))
                <flux:callout icon="check-circle" variant="success" data-test="respond-closed">
                    {{ $this->outcome === 'approved' ? __('inbox.respond.already_approved') : __('inbox.respond.task_completed') }}
                </flux:callout>
            @else
                <flux:callout icon="information-circle" data-test="respond-closed">
                    {{ match ($this->outcome) { 'rejected' => __('inbox.respond.already_rejected'), 'expired' => __('inbox.respond.expired'), default => __('inbox.respond.withdrawn') } }}
                </flux:callout>
            @endif
            <flux:button :href="route('workspaces.inbox.show', [$assignment->workspace, $assignment])" variant="ghost">{{ __('inbox.respond.open_in_app', ['app' => config('app.name')]) }}</flux:button>
        @else
            @if ($assignment->message)
                <div class="rounded-lg border border-zinc-200 p-4 text-sm whitespace-pre-line dark:border-zinc-700">{{ $assignment->message }}</div>
            @endif

            @if ($assignment->type === AssignmentType::Task)
                <form wire:submit="submit" class="flex flex-col gap-6">
                    @include('partials.form-fields', ['fields' => $this->fields, 'model' => 'values'])

                    <flux:error name="assignment" />

                    <flux:button type="submit" variant="primary" class="w-full" data-test="submit-task-button">{{ __('common.submit') }}</flux:button>
                </form>
            @else
            <div class="flex flex-col gap-6">
                <flux:textarea wire:model="comment" :label="__('inbox.show.comment_optional')" rows="3" autofocus />

                <flux:error name="assignment" />

                {{-- The answer the email's button asked for comes first; the other stays within reach. --}}
                <div class="flex flex-col gap-2">
                    @if ($decision === 'approve')
                        <flux:button variant="primary" icon="check" class="w-full" wire:click="approve" data-test="approve-button">{{ __('inbox.show.approve') }}</flux:button>
                        <flux:button variant="ghost" icon="x-mark" class="w-full" wire:click="reject" data-test="reject-button">{{ __('inbox.show.reject') }}</flux:button>
                    @else
                        <flux:button variant="danger" icon="x-mark" class="w-full" wire:click="reject" data-test="reject-button">{{ __('inbox.show.reject') }}</flux:button>
                        <flux:button variant="ghost" icon="check" class="w-full" wire:click="approve" data-test="approve-button">{{ __('inbox.show.approve') }}</flux:button>
                    @endif
                </div>
            </div>
            @endif

            <div class="flex flex-col items-center gap-1 text-center">
                <flux:text class="text-xs text-zinc-500 dark:text-zinc-400">
                    {{ __('inbox.respond.responding_as', ['name' => $assignment->assignee->name]) }}
                    @if ($assignment->due_at)
                        {{ __('notifications.assignment.respond_by', ['time' => $assignment->due_at->toDayDateTimeString()]) }}
                    @endif
                </flux:text>
                <flux:link :href="route('workspaces.inbox.show', [$assignment->workspace, $assignment])" class="text-xs">{{ __('inbox.respond.open_in_app', ['app' => config('app.name')]) }}</flux:link>
            </div>
        @endif
    @endif
</div>
