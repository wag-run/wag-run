<?php

namespace App\Http\Controllers\Executions;

use App\Engine\Engine;
use App\Enums\ExecutionStatus;
use App\Events\ExecutionsChanged;
use App\Http\Controllers\Controller;
use App\Models\Execution;
use App\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Runs list: every run of a workspace, newest first, filtered by
 * workflow and status, kept up to date as runs start and change status.
 */
class ExecutionsController extends Controller
{
    public function index(Request $request, Workspace $workspace): Response
    {
        $workflow = $request->string('workflow')->toString() ?: null;
        $status = $request->string('status')->toString();
        $canCancel = $request->user()->can('cancel-executions', $workspace);

        return Inertia::render('executions/index', [
            'title' => __('runs.index.title'),
            'runRemoved' => (bool) session('run_removed'),
            'filters' => ['workflow' => $workflow ?? '', 'status' => $status],
            'workflows' => fn (): array => $workspace->workflows()->orderBy('name')->get(['id', 'name'])
                ->map(fn ($workflow): array => ['id' => $workflow->id, 'name' => $workflow->name])->all(),
            'statuses' => collect(ExecutionStatus::cases())
                ->map(fn (ExecutionStatus $case): array => ['value' => $case->value, 'label' => $case->label()])->all(),
            'canCancel' => $canCancel,
            'executions' => Inertia::live(fn (): array => $this->executions($workspace, $workflow, $status, $canCancel), on: new ExecutionsChanged($workspace->id)),
            'urls' => ['self' => route('workspaces.executions', $workspace)],
        ]);
    }

    /**
     * Cancel a run that hasn't finished, such as one queued behind its
     * workflow's runs per minute, from the list or from the run's page.
     */
    public function cancel(Request $request, Workspace $workspace, Execution $execution, Engine $engine): RedirectResponse
    {
        Gate::authorize('cancel-executions', $workspace);

        if ($execution->refresh()->isUnfinished()) {
            $engine->cancel($execution, $request->user());
            Inertia::flash('toast', ['text' => __('runs.show.run_cancelled')]);
        }

        return back();
    }

    /**
     * One page of runs, as the table shows them.
     *
     * @return array<string, mixed>
     */
    protected function executions(Workspace $workspace, ?string $workflow, string $status, bool $canCancel): array
    {
        return $workspace->executions()
            ->with(['workflow', 'version', 'triggeredBy'])
            ->when($workflow, fn ($query) => $query->where('workflow_id', $workflow))
            ->when(ExecutionStatus::tryFrom($status), fn ($query, ExecutionStatus $status) => $query->where('status', $status))
            ->latest('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (Execution $execution): array => [
                'id' => $execution->id,
                'reference' => Execution::reference($execution->id),
                'url' => route('workspaces.executions.show', [$workspace, $execution]),
                'workflow' => $execution->workflow->name,
                'version' => $execution->version->shortLabel(),
                'isTest' => (bool) $execution->is_test,
                'status' => ['label' => $execution->status->label(), 'color' => $execution->status->color()],
                'trigger' => __('runs.trigger_types.'.$execution->trigger_type),
                'triggeredBy' => $execution->triggeredBy?->name,
                'started' => $execution->started_at?->diffForHumans(),
                'queued' => $execution->started_at === null ? __('runs.queued_time', ['time' => $execution->created_at->diffForHumans()]) : null,
                'duration' => $execution->durationForHumans(),
                'isUnfinished' => $execution->isUnfinished(),
                'cancelUrl' => $canCancel ? route('workspaces.executions.cancel', [$workspace, $execution]) : null,
            ])
            ->toArray();
    }
}
