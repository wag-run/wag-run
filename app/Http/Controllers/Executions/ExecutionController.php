<?php

namespace App\Http\Controllers\Executions;

use App\Engine\Editor\CanvasMapper;
use App\Engine\Editor\RunCanvas;
use App\Engine\Engine;
use App\Engine\LoopResults;
use App\Engine\NodeRegistry;
use App\Engine\Redactor;
use App\Engine\RunVariables;
use App\Engine\Scope;
use App\Enums\ExecutionStatus;
use App\Enums\StepStatus;
use App\Enums\WaitType;
use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Models\DelegatedAccess;
use App\Models\Execution;
use App\Models\ExecutionStep;
use App\Models\Workspace;
use App\Services\WorkflowFiles;
use App\Support\Audit;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A run's page: the workflow as the run went through it, its steps, and
 * the selected step's detail (?step=). The page polls while the run is in
 * progress, reloading everything but the canvas, whose node statuses and
 * moving dots come in their own props.
 */
class ExecutionController extends Controller
{
    /**
     * Settings of the version's nodes, by id.
     *
     * @var array<string, array<string, mixed>>
     */
    protected array $nodeSettings = [];

    /**
     * Names of the version's nodes, by id.
     *
     * @var array<string, string>
     */
    protected array $nodeNames = [];

    public function __construct(protected RunCanvas $runCanvas, protected NodeRegistry $registry) {}

    public function show(Request $request, Workspace $workspace, Execution $execution, Engine $engine): Response
    {
        $execution->loadMissing(['workflow', 'version', 'triggeredBy', 'actsAs', 'cancelledBy', 'parentStep']);
        $user = $request->user();
        $steps = $execution->steps()->with('childExecutions')->orderBy('id')->get();
        $graph = $execution->version->toGraph();
        $this->nodeNames = array_map(fn ($node) => $node->name, $graph->nodes);
        $this->nodeSettings = array_map(fn ($node) => $node->config, $graph->nodes);
        $statuses = $this->runCanvas->statuses($steps);
        $offersRerun = $execution->status === ExecutionStatus::Failed && $user->can('run-workflows', $workspace);
        $ran = $steps->pluck('node_id')->unique()->all();
        $reference = Execution::reference($execution->id);

        return Inertia::render('executions/show', [
            'title' => __('common.run_number', ['id' => $reference]).' · '.$execution->workflow->name,
            'run' => [
                'id' => $execution->id,
                'heading' => __('common.run_number', ['id' => $reference]).' · '.$execution->workflow->name,
                'details' => $this->details($execution),
                'status' => $execution->status->value,
                'statusLabel' => $execution->status->label(),
                'statusColor' => $execution->status->color(),
                'isTest' => (bool) $execution->is_test,
                'isUnfinished' => $execution->isUnfinished(),
                'parent' => $execution->parentStep ? [
                    'text' => __('runs.show.started_by_run_id', ['id' => Execution::reference($execution->parentStep->execution_id)]),
                    'url' => route('workspaces.executions.show', [$workspace, $execution->parentStep->execution_id]),
                ] : null,
                'error' => $execution->error ? [
                    'message' => $execution->error['message'] ?? __('common.run_failed'),
                    'at' => isset($execution->error['node_id']) ? __('runs.show.at_node', ['node' => $this->nodeNames[$execution->error['node_id']] ?? $execution->error['node_id']]) : null,
                ] : null,
                'cancelledBy' => $execution->cancelledBy ? __('runs.show.cancelled_by_name', ['name' => $execution->cancelledBy->name]) : null,
                'realValuesUntil' => $execution->real_values_until?->diffForHumans(),
                'output' => $execution->output !== null && $execution->status === ExecutionStatus::Complete ? $this->json($execution->output) : null,
            ],
            'canCancel' => $execution->isUnfinished() && $user->can('cancel-executions', $workspace),
            'offersRerun' => $offersRerun,
            'rerunProblem' => $offersRerun ? $engine->rerunProblem($execution) : null,
            'canvas' => fn (): array => $this->canvas($execution, $steps),
            'statuses' => fn (): array => collect($graph->nodes)->keys()
                ->mapWithKeys(fn (string $id): array => [$id => $this->runCanvas->statusData($statuses[$id] ?? RunCanvas::NOT_RUN)])
                ->all(),
            'activeEdges' => fn (): array => $this->runCanvas->activeEdges($execution, app(CanvasMapper::class)->toCanvas($graph)['edges'], $statuses),
            'steps' => $steps->map(fn (ExecutionStep $step): array => [
                'id' => $step->id,
                'nodeId' => $step->node_id,
                'name' => $this->nodeNames[$step->node_id] ?? $step->node_id,
                'details' => collect([
                    $this->typeLabel($step),
                    $step->attempt > 1 ? __('runs.show.attempt_n_2', ['n' => $step->attempt]) : null,
                    RunCanvas::iterationLabel($step),
                ])->filter()->join(' · '),
                'statusLabel' => $step->status->label(),
                'statusColor' => $step->status->color(),
            ])->values()->all(),
            'emptySteps' => match ($execution->status) {
                ExecutionStatus::Skipped => __('runs.show.skipped_because_another_run_was'),
                ExecutionStatus::Queued => __('runs.show.queued_behind_run_limit'),
                default => __('runs.show.no_steps_yet'),
            },
            'notRun' => ($notRun = array_values(array_diff(array_keys($this->nodeNames), $ran))) ? [
                'heading' => $execution->isUnfinished() ? __('runs.show.not_reached_yet') : __('common.not_run'),
                'names' => collect($notRun)->map(fn (string $id) => $this->nodeNames[$id])->join(', '),
            ] : null,
            'triggerInput' => $execution->input ? [
                'json' => $this->json($execution->input),
                'files' => $this->files($workspace, $execution, $execution->input),
            ] : null,
            'variables' => $this->variables($execution),
            'selected' => fn (): ?array => $this->selected($request, $workspace, $execution, $steps),
            'urls' => [
                'self' => route('workspaces.executions.show', [$workspace, $execution]),
                'back' => route('workspaces.executions', [$workspace, 'workflow' => $execution->workflow_id]),
                'workflow' => route('workspaces.workflows.edit', [$workspace, $execution->workflow]),
                'cancel' => route('workspaces.executions.cancel', [$workspace, $execution]),
                'rerun' => route('workspaces.executions.rerun', [$workspace, $execution]),
            ],
        ]);
    }

    /**
     * Re-run the failed run from the step that failed. Finished steps keep
     * their results; the run carries on as the person it first acted as.
     */
    public function rerun(Workspace $workspace, Execution $execution, Engine $engine): RedirectResponse
    {
        Gate::authorize('run-workflows', $workspace);

        try {
            $engine->rerun($execution->refresh());
        } catch (\InvalidArgumentException $e) {
            Inertia::flash('toast', ['text' => $e->getMessage(), 'variant' => 'danger']);

            return back();
        }

        Audit::record('run.rerun', $execution, $workspace, ['workflow' => $execution->workflow->name], label: Execution::reference($execution->id));
        Inertia::flash('toast', ['text' => __('runs.show.run_started_again'), 'variant' => 'success']);

        return back();
    }

    /**
     * The line under the heading: version, trigger, who started it, when,
     * and how long it took.
     */
    protected function details(Execution $execution): string
    {
        return collect([
            $execution->version->label(),
            __('runs.trigger_types.'.$execution->trigger_type),
            $execution->triggeredBy ? __('runs.show.by_name', ['name' => $execution->triggeredBy->name]) : null,
            $execution->started_at?->toDayDateTimeString() ?? __('runs.queued_time', ['time' => $execution->created_at->toDayDateTimeString()]),
            $execution->durationForHumans(),
        ])->filter()->join(' · ');
    }

    /**
     * The graph of the run's version, nodes shaped for React Flow, with
     * nodes that can't be dragged or connected. Statuses come separately.
     *
     * @param  Collection<int, ExecutionStep>  $steps
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    protected function canvas(Execution $execution, Collection $steps): array
    {
        $canvas = $this->runCanvas->toCanvas($execution, $steps);
        $canvas['nodes'] = array_map(function (array $node): array {
            $node['type'] = ($node['data']['isNote'] ?? false) ? 'note' : 'wag';

            if ($node['type'] === 'note') {
                $node['selectable'] = false;
            }

            return $node;
        }, $canvas['nodes']);

        return $canvas;
    }

    /**
     * The selected step's detail, from ?step=, or null for the list of steps.
     *
     * @param  Collection<int, ExecutionStep>  $steps
     * @return array<string, mixed>|null
     */
    protected function selected(Request $request, Workspace $workspace, Execution $execution, Collection $steps): ?array
    {
        $step = $steps->firstWhere('id', $request->integer('step'));

        if (! $step) {
            return null;
        }

        $redactor = Redactor::forShowing($workspace, $execution);
        $loopResults = new LoopResults($steps);
        $output = $loopResults->outputOf($step);
        $settings = $this->settingsOf($step, $redactor);
        $iterations = $this->iterations($step, $steps);
        $attempts = $steps->where('node_id', $step->node_id)->where('scope_key', $step->scope_key)->values();
        $delegated = $this->delegatedAccessOf($step);

        return [
            'id' => $step->id,
            'nodeId' => $step->node_id,
            'name' => $this->nodeNames[$step->node_id] ?? $step->node_id,
            'details' => collect([
                $this->typeLabel($step),
                __('runs.show.attempt_n', ['n' => $step->attempt]),
                RunCanvas::iterationLabel($step),
            ])->filter()->join(' · '),
            'statusLabel' => $step->status->label(),
            'statusColor' => $step->status->color(),
            'timing' => $step->started_at
                ? $step->started_at->toTimeString().($step->finished_at ? ' · '.$step->started_at->diffForHumans($step->finished_at, syntax: CarbonInterface::DIFF_ABSOLUTE, short: true) : '')
                : null,
            'waiting' => $step->status === StepStatus::Waiting && $step->resume_at
                ? ($step->wait_type === WaitType::Timer
                    ? __('runs.show.resumes_time', ['time' => $step->resume_at->diffForHumans()])
                    : __('runs.show.times_out_time', ['time' => $step->resume_at->toDayDateTimeString()]))
                : null,
            'iterations' => count($iterations) > 1 ? array_map(fn (array $iteration): array => [
                'stepId' => $iteration['scope'] === $step->scope_key ? $step->id : $iteration['step_id'],
                'label' => ($iteration['counted'] ? __('runs.show.iteration_label_of_count', ['label' => $iteration['label'], 'count' => count($iterations)]) : $iteration['label']).' · '.$iteration['status']->label(),
                'current' => $iteration['scope'] === $step->scope_key,
            ], $iterations) : [],
            'attempts' => $attempts->count() > 1 ? $attempts->map(fn (ExecutionStep $attempt): array => ['id' => $attempt->id, 'attempt' => $attempt->attempt])->all() : [],
            'assignments' => $this->assignments($step)->map(fn (Assignment $assignment): array => [
                'id' => $assignment->id,
                'heading' => __('runs.show.type_for_name', ['type' => $assignment->type->label(), 'name' => $assignment->assignee->name]),
                'text' => $assignment->status->label().($assignment->due_at && $assignment->isPending() ? ' · '.__('common.due_time', ['time' => $assignment->due_at->diffForHumans()]) : ''),
            ])->all(),
            'delegated' => $delegated ? [
                ...$delegated,
                'actsAs' => $execution->actsAs ? ['name' => $execution->actsAs->name, 'email' => $execution->actsAs->email] : null,
            ] : null,
            'children' => $step->childExecutions->map(fn (Execution $child): array => [
                'id' => $child->id,
                'text' => __('runs.show.child_run_id_status', ['id' => Execution::reference($child->id), 'status' => $child->status->label()]),
                'url' => route('workspaces.executions.show', [$workspace, $child]),
            ])->all(),
            'error' => $this->filled($step->error) ? $this->json($step->error) : null,
            'errorFiles' => $this->filled($step->error) ? $this->files($workspace, $execution, $step->error) : [],
            'input' => $this->filled($step->input) ? [
                'json' => $this->json($step->input),
                'settings' => $settings !== null ? $this->json($settings) : null,
                'files' => $this->files($workspace, $execution, $step->input),
            ] : null,
            'output' => $this->filled($output) ? [
                'json' => $this->json($output),
                'files' => $this->files($workspace, $execution, $output),
            ] : null,
        ];
    }

    protected function filled(mixed $value): bool
    {
        return $value !== null && $value !== [];
    }

    /**
     * The selected node's runs, one entry per loop iteration in the order
     * they started, each pointing at its latest attempt. Empty when the node
     * ran outside a loop.
     *
     * A loop that repeats has no total to show, so its entries are not
     * counted ("Iteration 3", not "Iteration 3 of 5").
     *
     * @param  Collection<int, ExecutionStep>  $steps
     * @return list<array{scope: string, label: string, counted: bool, step_id: int, status: StepStatus}>
     */
    protected function iterations(ExecutionStep $step, Collection $steps): array
    {
        if ($step->scope_key === '') {
            return [];
        }

        $repeatingLoops = $steps->filter(fn (ExecutionStep $candidate) => (bool) ($candidate->state['repeat'] ?? false))->pluck('id')->values()->all();

        return $steps
            ->where('node_id', $step->node_id)
            ->groupBy('scope_key')
            ->map(fn ($attempts, string $scope) => [
                'scope' => $scope,
                'label' => (string) RunCanvas::scopeLabel($scope),
                'counted' => ! in_array(Scope::innermost($scope)['loop_step_id'] ?? null, $repeatingLoops, true),
                'step_id' => $attempts->last()->id,
                'status' => $attempts->last()->status,
                'first_id' => $attempts->first()->id,
            ])
            ->sortBy('first_id')
            ->map(fn (array $iteration) => array_diff_key($iteration, ['first_id' => true]))
            ->values()
            ->all();
    }

    /**
     * A step's type as the editor labels its node, which can depend on the
     * node's settings in the run's version.
     */
    protected function typeLabel(ExecutionStep $step): string
    {
        return $this->registry->has($step->node_type) ? $this->registry->make($step->node_type)->labelFor($this->nodeSettings[$step->node_id] ?? []) : $step->node_type;
    }

    /**
     * A step's settings as they were written in the run's version, with
     * placeholders left as typed, for the fields its input recorded. A
     * field the node left unset reads as its input does. Null when that is
     * no different from the input, or the version no longer has the node.
     *
     * @return array<string, mixed>|null
     */
    protected function settingsOf(ExecutionStep $step, Redactor $redactor): ?array
    {
        $written = $this->nodeSettings[$step->node_id] ?? null;
        $input = $step->input;

        if ($written === null || ! is_array($input) || $input === []) {
            return null;
        }

        $settings = [];

        foreach ($input as $name => $value) {
            $settings[$name] = array_key_exists($name, $written) ? $redactor->mask($written[$name]) : $value;
        }

        return $settings === $input ? null : $settings;
    }

    /**
     * The delegated access entry a step's authentication setting named, so
     * the panel can say whom it acted as. Null for a step that used none.
     *
     * @return array{label: string, tokenFrom: string|null}|null
     */
    protected function delegatedAccessOf(ExecutionStep $step): ?array
    {
        $reference = collect(is_array($step->input) ? $step->input : [])->first(fn (mixed $value) => DelegatedAccess::idFromReference($value) !== null);

        if ($reference === null) {
            return null;
        }

        $entry = DelegatedAccess::query()->with('provider')->find(DelegatedAccess::idFromReference($reference));

        return [
            'label' => $entry?->label() ?? __('delegated_access.title'),
            'tokenFrom' => $entry ? __('delegated_access.run.token_from_value', ['provider' => $entry->provider->name, 'method' => $entry->method->label()]) : null,
        ];
    }

    /**
     * @return Collection<int, Assignment>
     */
    protected function assignments(ExecutionStep $step): Collection
    {
        $order = array_flip(array_values((array) ($step->state['assignment_ids'] ?? [])));

        return Assignment::query()->with('assignee')->where('execution_step_id', $step->id)->get()
            ->sortBy(fn (Assignment $assignment) => $order[$assignment->id] ?? PHP_INT_MAX)
            ->values()
            ->toBase();
    }

    /**
     * The workflow variables this run's version declares, with their
     * values as they are now. Read on every refresh, so they follow a run
     * in progress.
     *
     * @return list<array{name: string, type: string, value: string}>
     */
    protected function variables(Execution $execution): array
    {
        $declared = $execution->version->toGraph()->variables;

        if ($declared === []) {
            return [];
        }

        $values = app(RunVariables::class)->all($execution);
        $variables = [];

        foreach ($declared as $variable) {
            $value = $values[$variable->name] ?? null;

            $variables[] = [
                'name' => $variable->name,
                'type' => $variable->valueType()?->label() ?? $variable->type,
                'value' => Str::limit(match (true) {
                    $value === null => '',
                    is_string($value) => $value,
                    default => $this->json($value),
                }, 2000),
            ];
        }

        return $variables;
    }

    /**
     * Download links for the files in a run's value (a step's input or
     * output, or the trigger input).
     *
     * @return list<array{id: string, name: string, details: string, url: string}>
     */
    protected function files(Workspace $workspace, Execution $execution, mixed $value): array
    {
        return array_map(fn (array $reference): array => [
            'id' => $reference['id'],
            'name' => $reference['name'],
            'details' => $reference['mime'].' · '.Number::fileSize((int) $reference['size']),
            'url' => route('workspaces.executions.files.download', [$workspace, $execution, $reference['id']]),
        ], WorkflowFiles::referencesIn($value));
    }

    protected function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
