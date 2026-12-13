<?php

namespace App\Engine;

use App\Engine\Events\ExecutionFinished;
use App\Engine\Graph\WorkflowGraph;
use App\Engine\Masking\MaskedValues;
use App\Engine\Masking\MaskRules;
use App\Enums\ConcurrencyPolicy;
use App\Enums\ExecutionStatus;
use App\Enums\MaskedSlot;
use App\Enums\NodeKind;
use App\Enums\ResumeReason;
use App\Enums\StepStatus;
use App\Enums\WaitType;
use App\Models\Execution;
use App\Models\ExecutionStep;
use App\Models\Organization;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowVersion;
use App\Services\WorkflowFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use RuntimeException;

/**
 * The engine's public API: start, cancel, resume, and re-run runs.
 */
class Engine
{
    public const DEFAULT_MAX_CHAIN_DEPTH = 10;

    public const DEFAULT_MAX_RUNS_PER_MINUTE = 60;

    /**
     * The error code on a run cancelled because its workflow already had
     * as many runs queued behind its runs per minute as it may.
     */
    public const RUN_LIMIT_REACHED = 'run_limit_reached';

    /**
     * The error code on a run that failed before it started because its
     * trigger requires inputs it was not given.
     */
    public const REQUIRED_INPUT_MISSING = 'required_input_missing';

    /**
     * The error code on a run that failed before its first step because a
     * workflow variable's starting value could not be worked out.
     */
    public const VARIABLE_COULD_NOT_START = 'variable_could_not_start';

    public function __construct(
        protected Coordinator $coordinator,
        protected NodeRegistry $registry,
        protected WorkflowFiles $files,
        protected RunVariables $variables,
        protected MaskedValues $masked,
    ) {}

    /**
     * Start a run of the workflow's published version. Every workflow can be
     * started manually; without a trigger node id, the run starts at its
     * first trigger with $input as that trigger's payload.
     *
     * With $version, the run is pinned to that version instead; a draft
     * snapshot makes it a test run, which ignores the workflow's concurrency
     * setting so testing never skips or cancels live runs.
     *
     * A run another run started, waiting on it ($parentStep) or not
     * ($startedBy), is one level deeper in the chain. Past the organization's
     * maximum chain depth the run is created already cancelled, which stops
     * loops such as A starting B starting A.
     *
     * A run acts as the person who started it ($user): steps whose
     * authentication is a delegated access entry get a token for that person.
     * A run another workflow started acts as the same person as the run that
     * started it. A run nobody started acts as no one.
     *
     * A workflow may also start only so many runs a minute (its own limit, or
     * the organization's), which slows down loops the chain cannot see, such
     * as a workflow whose action fires its own trigger in another app. Runs
     * past it are created Queued, and startQueued() starts them, oldest
     * first, as the limit frees up. While a workflow has queued runs, new
     * ones join the queue behind them, so runs start in the order they came.
     * Past max_queued runs waiting, a new run is created already cancelled.
     * Test runs are never limited or queued.
     *
     * @param  array<string, mixed>  $input
     */
    public function start(
        Workflow $workflow,
        array $input = [],
        ?User $user = null,
        string $triggerType = 'manual',
        ?string $triggerNodeId = null,
        ?ExecutionStep $parentStep = null,
        ?Execution $startedBy = null,
        ?WorkflowVersion $version = null,
    ): Execution {
        $version ??= $workflow->publishedVersion
            ?? throw new RuntimeException(__('engine.workflow_name_has_no_published', ['name' => $workflow->name]));
        $isTest = $version->is_draft;

        $graph = $version->toGraph();
        $triggerNodeId ??= $this->firstTrigger($graph->nodes);

        if ($triggerNodeId === null || ! $graph->has($triggerNodeId)) {
            throw new InvalidArgumentException(__('engine.workflow_name_has_no_trigger', ['name' => $workflow->name]));
        }

        $parent = $parentStep === null ? $startedBy : $parentStep->execution;
        $chainDepth = ($parent === null ? 0 : $parent->chain_depth) + 1;

        $execution = DB::transaction(function () use ($workflow, $version, $graph, $isTest, $input, $user, $triggerType, $triggerNodeId, $parentStep, $parent, $chainDepth) {
            Workflow::query()->lockForUpdate()->find($workflow->id);

            $redactor = Redactor::forWorkspace($workflow->workspace);
            [$maskedInput, $realInput] = $redactor->split($input, MaskRules::for($graph->node($triggerNodeId)));

            $attributes = [
                'workspace_id' => $workflow->workspace_id,
                'workflow_id' => $workflow->id,
                'workflow_version_id' => $version->id,
                'trigger_type' => $triggerType,
                'trigger_node_id' => $triggerNodeId,
                'input' => $maskedInput,
                'let_through' => $redactor->letThrough() ?: null,
                'triggered_by' => $user?->id,
                'acts_as' => $user->id ?? ($triggerType === 'workflow' ? $parent?->acts_as : null),
                'parent_step_id' => $parentStep?->id,
                'chain_depth' => $chainDepth,
                'is_test' => $isTest,
            ];

            $maxDepth = $workflow->workspace->organization->max_chain_depth ?? self::DEFAULT_MAX_CHAIN_DEPTH;

            if ($chainDepth > $maxDepth) {
                return $this->stop($attributes, ['message' => __('engine.chain_depth_limit_reached', ['max' => $maxDepth])]);
            }

            $missing = $this->missingInputs($graph->node($triggerNodeId), $input);

            if ($missing !== []) {
                return $this->stop($attributes, [
                    'message' => trans_choice('engine.required_inputs_missing', count($missing), ['inputs' => implode(', ', $missing)]),
                    'code' => self::REQUIRED_INPUT_MISSING,
                ], ExecutionStatus::Failed);
            }

            if (! $isTest) {
                $queued = $workflow->executions()->where('status', ExecutionStatus::Queued)->count();

                if ($queued > 0 || RateLimiter::tooManyAttempts($this->limiterKey($workflow), $this->maxRunsPerMinute($workflow))) {
                    return $this->queue($workflow, $attributes, $queued, $realInput);
                }
            }

            return $this->begin($workflow, new Execution($attributes), $graph, $redactor, $input, $realInput);
        });

        $this->files->claim($execution, $input);

        return $execution;
    }

    /**
     * Start the workflow's queued runs, oldest first, as far as its runs per
     * minute allow. Each starts as a new run would, so the workflow's
     * concurrency setting applies now, not when the run was queued; its
     * chain depth and inputs were checked when it was queued. A disabled
     * workflow's queued runs are left waiting until it is enabled again.
     *
     * @return int how many runs left the queue, started or skipped
     */
    public function startQueued(Workflow $workflow): int
    {
        $count = 0;

        while ($this->startNextQueued($workflow)) {
            $count++;
        }

        return $count;
    }

    protected function startNextQueued(Workflow $workflow): bool
    {
        return DB::transaction(function () use ($workflow) {
            $workflow = Workflow::query()->lockForUpdate()->find($workflow->id);

            if (! $workflow?->is_enabled || RateLimiter::tooManyAttempts($this->limiterKey($workflow), $this->maxRunsPerMinute($workflow))) {
                return false;
            }

            $execution = $workflow->executions()
                ->where('status', ExecutionStatus::Queued)
                ->oldest()
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($execution === null) {
                return false;
            }

            $this->begin($workflow, $execution, $this->coordinator->graphFor($execution), Redactor::forExecution($execution));

            return true;
        });
    }

    /**
     * Start a run that is due to start, new or queued: apply the workflow's
     * concurrency setting, count the run toward its runs per minute, and
     * queue its first step. A new run is not saved yet; a queued one already
     * kept its input's real values and claimed its files.
     *
     * @param  array<string, mixed>  $input  a new run's input
     * @param  list<array{path: list<string|int>, value: mixed}>  $realInput  the real values a new run's input masks replaced
     */
    protected function begin(Workflow $workflow, Execution $execution, WorkflowGraph $graph, Redactor $redactor, array $input = [], array $realInput = []): Execution
    {
        $isNew = ! $execution->exists;
        $execution->forceFill(['started_at' => now()]);

        if (! $execution->is_test) {
            $inProgress = $workflow->executions()->where('is_test', false)->whereIn('status', ExecutionStatus::inProgress());

            if ($workflow->concurrency === ConcurrencyPolicy::SkipIfRunning && $inProgress->exists()) {
                $execution->forceFill(['status' => ExecutionStatus::Skipped, 'finished_at' => now()])->save();

                if (! $isNew) {
                    $this->masked->forget($execution);
                }

                DB::afterCommit(fn () => event(new ExecutionFinished($execution)));
                $this->coordinator->notifyParent($execution);

                return $execution;
            }

            if ($workflow->concurrency === ConcurrencyPolicy::CancelPrevious) {
                foreach ($inProgress->pluck('id') as $previousId) {
                    $this->coordinator->locked($previousId, fn (Execution $locked) => $this->coordinator->finish($locked, ExecutionStatus::Cancelled));
                }
            }

            RateLimiter::hit($this->limiterKey($workflow), 60);
        }

        $execution->forceFill(['status' => ExecutionStatus::Running])->save();

        if ($isNew) {
            $this->masked->keep($execution->id, null, MaskedSlot::Trigger, $realInput);
            $this->files->claim($execution, $input);
        }

        try {
            $this->variables->start($execution, $graph, $redactor);
        } catch (RuntimeException $e) {
            $this->coordinator->finish($execution, ExecutionStatus::Failed, error: ['message' => $e->getMessage(), 'code' => self::VARIABLE_COULD_NOT_START]);

            return $execution;
        }

        $this->coordinator->startAt($execution, $execution->trigger_node_id);

        return $execution;
    }

    /**
     * Create a run past the workflow's runs per minute as Queued, keeping its
     * input's real values for when it starts. Past max_queued runs waiting,
     * it is created already cancelled instead.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<array{path: list<string|int>, value: mixed}>  $realInput
     */
    protected function queue(Workflow $workflow, array $attributes, int $queued, array $realInput): Execution
    {
        $maxQueued = (int) config('workflows.runs.max_queued');

        if ($queued >= $maxQueued) {
            return $this->stop($attributes, [
                'message' => __('engine.run_queue_full', ['max' => number_format($maxQueued), 'limit' => $this->maxRunsPerMinute($workflow)]),
                'code' => self::RUN_LIMIT_REACHED,
            ]);
        }

        $execution = Execution::create([...$attributes, 'status' => ExecutionStatus::Queued]);
        $this->masked->keep($execution->id, null, MaskedSlot::Trigger, $realInput);

        return $execution;
    }

    protected function maxRunsPerMinute(Workflow $workflow): int
    {
        return $workflow->max_runs_per_minute ?? $workflow->workspace->organization->max_runs_per_minute ?? self::DEFAULT_MAX_RUNS_PER_MINUTE;
    }

    protected function limiterKey(Workflow $workflow): string
    {
        return 'workflow-runs:'.$workflow->id;
    }

    /**
     * The labels of the inputs the run's trigger requires that $input lacks.
     *
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    protected function missingInputs(Graph\GraphNode $trigger, array $input): array
    {
        return $this->registry->has($trigger->type) ? $this->registry->make($trigger->type)->missingInputs($trigger->config, $input) : [];
    }

    /**
     * Record a run that is stopped before it starts (cancelled, or failed
     * when what it was given cannot run), and tell the run waiting on it,
     * if any.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array{message: string, code?: string}  $error
     */
    protected function stop(array $attributes, array $error, ExecutionStatus $status = ExecutionStatus::Cancelled): Execution
    {
        $stopped = Execution::create([...$attributes, 'status' => $status, 'started_at' => now(), 'finished_at' => now(), 'error' => $error]);

        DB::afterCommit(fn () => event(new ExecutionFinished($stopped)));
        $this->coordinator->notifyParent($stopped);

        return $stopped;
    }

    /**
     * Cancel a run in progress: its open steps, and any child runs they wait
     * on, are marked cancelled.
     */
    public function cancel(Execution $execution, ?User $user = null): void
    {
        $this->coordinator->locked($execution->id, fn (Execution $locked) => $this->coordinator->finish($locked, ExecutionStatus::Cancelled, cancelledBy: $user));
    }

    /**
     * Why a run cannot be re-run from the step that failed, or null when it
     * can. Only a run that failed at a step can: one that failed before its
     * first step, or was ended by a Terminate node, has no step to go back
     * to. A run another run is waiting on is re-run from that run instead.
     * And the steps that run again must be able to read what earlier steps
     * gave them, so the real values behind the run's masks must still be
     * kept, unless it masked nothing.
     */
    public function rerunProblem(Execution $execution): ?string
    {
        if ($execution->status !== ExecutionStatus::Failed) {
            return __('engine.rerun.only_failed_runs');
        }

        if ($this->failedStep($execution) === null) {
            return __('engine.rerun.did_not_fail_at_a_step');
        }

        if ($execution->parent_step_id !== null) {
            return __('engine.rerun.started_by_another_run');
        }

        if ($execution->real_values_until?->isPast()) {
            return __('engine.rerun.real_values_gone');
        }

        return null;
    }

    /**
     * Re-run a failed run from the step that failed, in the same run and on
     * the workflow version it started on. Steps that finished keep their
     * results and are not run again.
     *
     * @throws InvalidArgumentException when the run cannot be re-run
     */
    public function rerun(Execution $execution): void
    {
        $this->coordinator->locked($execution->id, function (Execution $locked) {
            $problem = $this->rerunProblem($locked);

            if ($problem !== null) {
                throw new InvalidArgumentException($problem);
            }

            $this->coordinator->reopen($locked, $this->failedStep($locked));
        });
    }

    /**
     * The step a failed run stopped at.
     */
    protected function failedStep(Execution $execution): ?ExecutionStep
    {
        $stepId = $execution->error['step_id'] ?? null;

        return $stepId === null ? null : $execution->steps()->whereKey($stepId)->where('status', StepStatus::Failed)->first();
    }

    /**
     * Resume a step that is waiting on an outside response, such as an
     * approval decision or a submitted task form.
     *
     * @param  array<string, mixed>  $payload
     */
    public function respond(ExecutionStep $step, array $payload = []): void
    {
        if ($step->status !== StepStatus::Waiting || $step->wait_type !== WaitType::External) {
            throw new InvalidArgumentException(__('engine.this_step_is_not_waiting'));
        }

        $this->coordinator->dispatchResume($step, ResumeReason::External, $payload);
    }

    /**
     * @param  array<string, Graph\GraphNode>  $nodes
     */
    protected function firstTrigger(array $nodes): ?string
    {
        foreach ($nodes as $node) {
            if ($this->registry->has($node->type) && $this->registry->make($node->type)->kind() === NodeKind::Trigger) {
                return $node->id;
            }
        }

        return null;
    }
}
