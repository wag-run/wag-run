<?php

use App\Engine\Editor\RunCanvas;
use App\Engine\Engine;
use App\Engine\LoopResults;
use App\Engine\NodeRegistry;
use App\Engine\Redactor;
use App\Engine\RunVariables;
use App\Engine\Scope;
use App\Enums\ExecutionStatus;
use App\Models\Assignment;
use App\Models\Execution;
use App\Models\ExecutionStep;
use App\Models\Workspace;
use App\Support\Audit;
use ArtisanFlow\WireFlow\Concerns\WithWireFlow;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    use WithWireFlow;

    public Workspace $workspace;

    public Execution $execution;

    public ?int $selectedStep = null;

    /**
     * Node statuses last sent to the canvas, so polling only redraws what changed.
     *
     * @var array<string, string>
     */
    public array $drawnStatuses = [];

    /**
     * Connections last drawn with a moving dot.
     *
     * @var list<string>
     */
    public array $drawnActiveEdges = [];

    public function mount(): void
    {
        $this->execution->loadMissing(['workflow', 'version', 'triggeredBy', 'actsAs', 'cancelledBy']);
        $this->drawnStatuses = app(RunCanvas::class)->statuses($this->steps);
        $this->drawnActiveEdges = app(RunCanvas::class)->activeEdges($this->execution, $this->canvas['edges'], $this->drawnStatuses);
    }

    /**
     * @return Collection<int, ExecutionStep>
     */
    #[Computed]
    public function steps(): Collection
    {
        return $this->execution->steps()->orderBy('id')->get();
    }

    /**
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    #[Computed]
    public function canvas(): array
    {
        return app(RunCanvas::class)->toCanvas($this->execution, $this->steps);
    }

    /**
     * The delegated access entry a step's authentication setting named, so
     * the panel can say whom it acted as. Null for a step that used none.
     *
     * @return array{label: string, token_from: string|null}|null
     */
    public function delegatedAccessOf(ExecutionStep $step): ?array
    {
        $reference = collect(is_array($step->input) ? $step->input : [])->first(fn (mixed $value) => \App\Models\DelegatedAccess::idFromReference($value) !== null);

        if ($reference === null) {
            return null;
        }

        $entry = \App\Models\DelegatedAccess::query()->with('provider')->find(\App\Models\DelegatedAccess::idFromReference($reference));

        return [
            'label' => $entry?->label() ?? __('delegated_access.title'),
            'token_from' => $entry ? __('delegated_access.run.token_from_value', ['provider' => $entry->provider->name, 'method' => $entry->method->label()]) : null,
        ];
    }

    #[Computed]
    public function step(): ?ExecutionStep
    {
        return $this->selectedStep ? $this->steps->firstWhere('id', $this->selectedStep) : null;
    }

    /**
     * A step's error, input, or output as the panel shows it. A finished
     * loop's output includes its results, as placeholders read it.
     */
    public function part(ExecutionStep $step, string $part): mixed
    {
        return $part === 'output' ? $this->loopResults->outputOf($step) : $step->{$part};
    }

    /**
     * A step's settings as they were written in the run's version, with
     * placeholders left as typed, for the fields its input recorded. A
     * field the node left unset reads as its input does. Null when that is
     * no different from the input, or the version no longer has the node.
     *
     * @return array<string, mixed>|null
     */
    public function settingsOf(ExecutionStep $step): ?array
    {
        $written = $this->nodeSettings[$step->node_id] ?? null;
        $input = $step->input;

        if ($written === null || ! is_array($input) || $input === []) {
            return null;
        }

        $settings = [];

        foreach ($input as $name => $value) {
            $settings[$name] = array_key_exists($name, $written) ? $this->redactor->mask($written[$name]) : $value;
        }

        return $settings === $input ? null : $settings;
    }

    #[Computed]
    public function redactor(): Redactor
    {
        return Redactor::forShowing($this->workspace, $this->execution);
    }

    #[Computed]
    public function loopResults(): LoopResults
    {
        return new LoopResults($this->steps);
    }

    #[Computed]
    public function canCancel(): bool
    {
        return $this->execution->isUnfinished() && Auth::user()->can('cancel-executions', $this->workspace);
    }

    /**
     * Whether to offer re-running the run from the step that failed: it
     * failed, and the person may start runs here.
     */
    #[Computed]
    public function offersRerun(): bool
    {
        return $this->execution->status === ExecutionStatus::Failed && Auth::user()->can('run-workflows', $this->workspace);
    }

    /**
     * Why the failed run cannot be re-run, or null when it can.
     */
    #[Computed]
    public function rerunProblem(): ?string
    {
        return app(Engine::class)->rerunProblem($this->execution);
    }

    /**
     * Names of the version's nodes, by id.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function nodeNames(): array
    {
        return array_map(fn ($node) => $node->name, $this->execution->version->toGraph()->nodes);
    }

    /**
     * Nodes of the pinned version that have no step row.
     *
     * @return list<string>
     */
    #[Computed]
    public function notRun(): array
    {
        $ran = $this->steps->pluck('node_id')->unique()->all();

        return array_values(array_diff(array_keys($this->nodeNames), $ran));
    }

    /**
     * A step's type as the editor labels its node, which can depend on the
     * node's settings in the run's version.
     */
    public function typeLabel(ExecutionStep $step): string
    {
        $registry = app(NodeRegistry::class);

        return $registry->has($step->node_type) ? $registry->make($step->node_type)->labelFor($this->nodeSettings[$step->node_id] ?? []) : $step->node_type;
    }

    /**
     * Settings of the version's nodes, by id.
     *
     * @return array<string, array<string, mixed>>
     */
    #[Computed]
    public function nodeSettings(): array
    {
        return array_map(fn ($node) => $node->config, $this->execution->version->toGraph()->nodes);
    }

    /**
     * Ids of the steps of loops that repeat until a condition stops them,
     * such as a While loop, and so have no total number of iterations.
     *
     * @return list<int>
     */
    #[Computed]
    public function repeatingLoops(): array
    {
        return $this->steps->filter(fn (ExecutionStep $step) => (bool) ($step->state['repeat'] ?? false))->pluck('id')->values()->all();
    }

    /**
     * The selected node's runs, one entry per loop iteration in the order
     * they started, each pointing at its latest attempt. Empty when the node
     * ran outside a loop.
     *
     * A loop that repeats has no total to show, so its entries are not
     * counted ("Iteration 3", not "Iteration 3 of 5").
     *
     * @return list<array{scope: string, label: string, counted: bool, step_id: int, status: \App\Enums\StepStatus}>
     */
    #[Computed]
    public function iterations(): array
    {
        if (! $this->step || $this->step->scope_key === '') {
            return [];
        }

        return $this->steps
            ->where('node_id', $this->step->node_id)
            ->groupBy('scope_key')
            ->map(fn ($attempts, string $scope) => [
                'scope' => $scope,
                'label' => (string) RunCanvas::scopeLabel($scope),
                'counted' => ! in_array(Scope::innermost($scope)['loop_step_id'] ?? null, $this->repeatingLoops, true),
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
     * Every attempt of the selected step's node in the same iteration.
     *
     * @return Collection<int, ExecutionStep>
     */
    #[Computed]
    public function attempts(): Collection
    {
        if (! $this->step) {
            return new Collection;
        }

        return $this->steps
            ->where('node_id', $this->step->node_id)
            ->where('scope_key', $this->step->scope_key)
            ->values();
    }

    public function updatedSelectedStep(): void
    {
        $this->selectedStep = $this->steps->firstWhere('id', $this->selectedStep)?->id;
    }

    public function selectNode(string $nodeId): void
    {
        $this->selectedStep = $this->steps->where('node_id', $nodeId)->last()?->id;
    }

    public function selectStep(int $stepId): void
    {
        $this->selectedStep = $this->steps->firstWhere('id', $stepId)?->id;
    }

    public function deselect(): void
    {
        $this->selectedStep = null;
    }

    public function cancel(Engine $engine): void
    {
        $this->authorize('cancel-executions', $this->workspace);

        if ($this->execution->refresh()->isUnfinished()) {
            $engine->cancel($this->execution, Auth::user());
            Flux::toast(text: __('runs.show.run_cancelled'));
        }

        $this->refreshRun();
    }

    /**
     * Re-run the failed run from the step that failed. Finished steps keep
     * their results; the run carries on as the person it first acted as.
     */
    public function rerun(Engine $engine): void
    {
        $this->authorize('run-workflows', $this->workspace);

        try {
            $engine->rerun($this->execution->refresh());
        } catch (\InvalidArgumentException $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());
            $this->refreshRun();

            return;
        }

        Audit::record('run.rerun', $this->execution, $this->workspace, ['workflow' => $this->execution->workflow->name], label: Execution::reference($this->execution->id));
        Flux::toast(variant: 'success', text: __('runs.show.run_started_again'));
        $this->refreshRun();
    }

    /**
     * Pick up progress while the run is in progress.
     */
    public function refreshRun(): void
    {
        $this->execution->refresh();
        unset($this->steps, $this->canvas, $this->step, $this->notRun, $this->canCancel, $this->offersRerun, $this->rerunProblem, $this->loopResults, $this->repeatingLoops);

        $runCanvas = app(RunCanvas::class);
        $statuses = $runCanvas->statuses($this->steps);

        foreach ($statuses as $nodeId => $status) {
            if (($this->drawnStatuses[$nodeId] ?? null) !== $status) {
                $this->flowUpdateNode($nodeId, ['data' => $runCanvas->statusData($status)]);
            }
        }

        $active = $runCanvas->activeEdges($this->execution, $this->canvas['edges'], $statuses);
        $changed = [
            ...array_fill_keys(array_diff($active, $this->drawnActiveEdges), ['animated' => 'dot']),
            ...array_fill_keys(array_diff($this->drawnActiveEdges, $active), ['animated' => false]),
        ];

        if ($changed !== []) {
            $this->flowUpdate(['edges' => $changed]);
        }

        $this->drawnStatuses = $statuses;
        $this->drawnActiveEdges = $active;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, Assignment>
     */
    public function assignments(ExecutionStep $step)
    {
        $order = array_flip(array_values((array) ($step->state['assignment_ids'] ?? [])));

        return Assignment::query()->with('assignee')->where('execution_step_id', $step->id)->get()
            ->sortBy(fn (Assignment $assignment) => $order[$assignment->id] ?? PHP_INT_MAX)
            ->values();
    }

    /**
     * The workflow variables this run's version declares, with their
     * values as they are now. Read on every refresh, so they follow a run
     * in progress.
     *
     * @return list<array{name: string, type: string, value: string}>
     */
    public function variables(): array
    {
        $declared = $this->execution->version->toGraph()->variables;

        if ($declared === []) {
            return [];
        }

        $values = app(RunVariables::class)->all($this->execution);
        $variables = [];

        foreach ($declared as $variable) {
            $value = $values[$variable->name] ?? null;

            $variables[] = [
                'name' => $variable->name,
                'type' => $variable->valueType()?->label() ?? $variable->type,
                'value' => \Illuminate\Support\Str::limit(match (true) {
                    $value === null => '',
                    is_string($value) => $value,
                    default => $this->json($value),
                }, 2000),
            ];
        }

        return $variables;
    }

    public function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function render()
    {
        return $this->view()->title(__('common.run_number', ['id' => \App\Models\Execution::reference($this->execution->id)]).' · '.$this->execution->workflow->name);
    }
}; ?>

<div class="-m-6 flex h-screen flex-col lg:-m-8" @if ($execution->isUnfinished()) wire:poll.2s="refreshRun" @endif>
    {{-- Top bar --}}
    <div class="flex flex-wrap items-center gap-3 border-b border-zinc-200 bg-white px-4 py-2 dark:border-zinc-700 dark:bg-zinc-900">
        <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('workspaces.executions', [$workspace, 'workflow' => $execution->workflow_id])" wire:navigate :aria-label="__('runs.show.back_to_runs')" />
        <div class="min-w-0">
            <flux:heading class="truncate">{{ __('common.run_number', ['id' => \App\Models\Execution::reference($execution->id)]) }} · {{ $execution->workflow->name }}</flux:heading>
            <flux:text class="text-xs">
                {{ $execution->version->label() }}
                · {{ __('runs.trigger_types.'.$execution->trigger_type) }}
                @if ($execution->triggeredBy) · {{ __('runs.show.by_name', ['name' => $execution->triggeredBy->name]) }} @endif
                · {{ $execution->started_at?->toDayDateTimeString() ?? __('runs.queued_time', ['time' => $execution->created_at->toDayDateTimeString()]) }}
                @if ($execution->durationForHumans()) · {{ $execution->durationForHumans() }} @endif
            </flux:text>
        </div>
        <flux:badge size="sm" :color="$execution->status->color()" data-test="run-status">{{ $execution->status->label() }}</flux:badge>
        @if ($execution->is_test)
            <flux:badge size="sm" color="violet" icon="beaker" data-test="test-run-badge">{{ __('runs.test_run') }}</flux:badge>
        @endif
        @if ($execution->parentStep)
            <flux:link class="text-sm" :href="route('workspaces.executions.show', [$workspace, $execution->parentStep->execution_id])" wire:navigate>
                {{ __('runs.show.started_by_run_id', ['id' => \App\Models\Execution::reference($execution->parentStep->execution_id)]) }}
            </flux:link>
        @endif

        <flux:spacer />

        <flux:button size="sm" icon="pencil-square" :href="route('workspaces.workflows.edit', [$workspace, $execution->workflow])" wire:navigate>{{ __('runs.show.open_workflow') }}</flux:button>
        @if ($this->canCancel)
            <flux:button size="sm" variant="danger" icon="stop" wire:click="cancel" data-test="cancel-run-button">{{ __('runs.show.cancel_run') }}</flux:button>
        @endif
    </div>

    @if ($execution->error)
        <flux:callout variant="danger" icon="exclamation-triangle" class="m-3" :heading="$execution->error['message'] ?? __('common.run_failed')">
            @if (isset($execution->error['node_id']))
                <flux:callout.text>{{ __('runs.show.at_node', ['node' => $this->nodeNames[$execution->error['node_id']] ?? $execution->error['node_id']]) }}</flux:callout.text>
            @endif
            @if ($this->offersRerun && $this->rerunProblem === null)
                <x-slot:actions>
                    <flux:button size="sm" icon="arrow-path" data-test="rerun-button"
                        x-on:click="$confirm({{ \Illuminate\Support\Js::from(['title' => __('runs.show.rerun_question'), 'message' => __('runs.show.rerun_message'), 'confirm' => __('runs.show.rerun_from_failed_step'), 'danger' => false]) }}).then((ok) => ok && $wire.rerun())">{{ __('runs.show.rerun_from_failed_step') }}</flux:button>
                </x-slot:actions>
                @if ($execution->real_values_until)
                    <flux:callout.text class="text-xs" data-test="rerun-until">{{ __('runs.show.rerun_until', ['time' => $execution->real_values_until->diffForHumans()]) }}</flux:callout.text>
                @endif
            @elseif ($this->offersRerun)
                <flux:callout.text class="text-xs" data-test="rerun-problem">{{ $this->rerunProblem }}</flux:callout.text>
            @endif
        </flux:callout>
    @elseif ($execution->cancelledBy)
        <flux:callout icon="stop" class="m-3" :heading="__('runs.show.cancelled_by_name', ['name' => $execution->cancelledBy->name])" />
    @endif

    <div class="flex min-h-0 flex-1">
        {{-- Canvas --}}
        <div class="relative min-w-0 flex-1">
            <x-flow
                :nodes="$this->canvas['nodes']"
                :edges="$this->canvas['edges']"
                :controls="true"
                :minimap="false"
                :fit-view-on-init="true"
                :edges-reconnectable="false"
                :default-edge-type="\App\Engine\Editor\CanvasMapper::EDGE_TYPE"
                background="dots"
                container-height="fill"
                class="h-full"
                @node-click="selectNode"
                @pane-click="deselect"
            >
                <x-slot:node>
                    @include('partials.workflow-canvas-node')
                </x-slot:node>
            </x-flow>
        </div>

        {{-- Steps and step detail --}}
        <aside class="w-[28rem] shrink-0 overflow-y-auto border-s border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900" data-test="run-inspector">
            @if ($this->step)
                @php($step = $this->step)
                <div class="mb-4 flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <flux:heading class="truncate">{{ $this->nodeNames[$step->node_id] ?? $step->node_id }}</flux:heading>
                        <flux:text class="text-xs">
                            {{ $this->typeLabel($step) }} · {{ __('runs.show.attempt_n', ['n' => $step->attempt]) }}
                            @if ($iteration = \App\Engine\Editor\RunCanvas::iterationLabel($step)) · {{ $iteration }} @endif
                        </flux:text>
                    </div>
                    <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="deselect" :aria-label="__('runs.show.back_to_all_steps')" />
                </div>

                @php($iterations = $this->iterations)
                @if (count($iterations) > 1)
                    @php($position = collect($iterations)->search(fn ($iteration) => $iteration['scope'] === $step->scope_key))
                    <div class="mb-3 flex items-center gap-1" data-test="iteration-switcher">
                        <flux:button size="sm" variant="ghost" icon="chevron-left" :disabled="$position === 0"
                            wire:click="selectStep({{ $iterations[max(0, $position - 1)]['step_id'] }})" :aria-label="__('runs.show.previous_iteration')" data-test="previous-iteration" />
                        <flux:select size="sm" wire:model.live="selectedStep" class="min-w-0 flex-1" data-test="iteration-select">
                            @foreach ($iterations as $index => $iteration)
                                <flux:select.option :value="$iteration['scope'] === $step->scope_key ? $step->id : $iteration['step_id']">
                                    {{ $iteration['counted'] ? __('runs.show.iteration_label_of_count', ['label' => $iteration['label'], 'count' => count($iterations)]) : $iteration['label'] }} · {{ $iteration['status']->label() }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:button size="sm" variant="ghost" icon="chevron-right" :disabled="$position === count($iterations) - 1"
                            wire:click="selectStep({{ $iterations[min(count($iterations) - 1, $position + 1)]['step_id'] }})" :aria-label="__('runs.show.next_iteration')" data-test="next-iteration" />
                    </div>
                @endif

                @if ($this->attempts->count() > 1)
                    <div class="mb-3 flex flex-wrap items-center gap-1" data-test="attempt-switcher">
                        <flux:text class="me-1 text-xs">{{ __('runs.show.attempts') }}</flux:text>
                        @foreach ($this->attempts as $attempt)
                            <flux:button size="xs" :variant="$attempt->id === $step->id ? 'primary' : 'ghost'" wire:click="selectStep({{ $attempt->id }})"
                                wire:key="attempt-{{ $attempt->id }}">{{ $attempt->attempt }}</flux:button>
                        @endforeach
                    </div>
                @endif

                <div class="mb-4 flex flex-wrap items-center gap-2 text-sm">
                    <flux:badge size="sm" :color="$step->status->color()">{{ $step->status->label() }}</flux:badge>
                    @if ($step->started_at)
                        <flux:text class="text-xs">{{ $step->started_at->toTimeString() }}
                            @if ($step->finished_at) · {{ $step->started_at->diffForHumans($step->finished_at, syntax: \Carbon\CarbonInterface::DIFF_ABSOLUTE, short: true) }} @endif
                        </flux:text>
                    @endif
                    @if ($step->status === \App\Enums\StepStatus::Waiting && $step->resume_at)
                        <flux:text class="text-xs">
                            {{ $step->wait_type === \App\Enums\WaitType::Timer
                                ? __('runs.show.resumes_time', ['time' => $step->resume_at->diffForHumans()])
                                : __('runs.show.times_out_time', ['time' => $step->resume_at->toDayDateTimeString()]) }}
                        </flux:text>
                    @endif
                </div>

                @foreach ($this->assignments($step) as $assignment)
                    <flux:callout wire:key="assignment-{{ $assignment->id }}" icon="user" class="mb-2 last-of-type:mb-4" :heading="__('runs.show.type_for_name', ['type' => $assignment->type->label(), 'name' => $assignment->assignee->name])">
                        <flux:callout.text>{{ $assignment->status->label() }}@if ($assignment->due_at && $assignment->isPending()) · {{ __('common.due_time', ['time' => $assignment->due_at->diffForHumans()]) }}@endif</flux:callout.text>
                    </flux:callout>
                @endforeach

                @if ($delegated = $this->delegatedAccessOf($step))
                    <dl class="mb-4 grid grid-cols-2 gap-3 rounded-lg border border-zinc-200 bg-zinc-50 p-3 text-sm dark:border-zinc-700 dark:bg-zinc-800/50" data-test="step-delegated-access">
                        <div>
                            <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('delegated_access.run.authentication') }}</dt>
                            <dd class="font-medium">{{ $delegated['label'] }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('delegated_access.run.acted_as') }}</dt>
                            <dd class="font-medium">
                                @if ($execution->actsAs)
                                    {{ $execution->actsAs->name }} <span class="font-normal text-zinc-500 dark:text-zinc-400">· {{ $execution->actsAs->email }}</span>
                                @else
                                    {{ __('delegated_access.run.nobody') }}
                                @endif
                            </dd>
                        </div>
                        @if ($delegated['token_from'])
                            <div class="col-span-2">
                                <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('delegated_access.run.token_from') }}</dt>
                                <dd>{{ $delegated['token_from'] }}</dd>
                            </div>
                        @endif
                    </dl>
                @endif

                @foreach ($step->childExecutions as $child)
                    <flux:link wire:key="child-{{ $child->id }}" class="mb-4 block text-sm" :href="route('workspaces.executions.show', [$workspace, $child])" wire:navigate>
                        {{ __('runs.show.child_run_id_status', ['id' => \App\Models\Execution::reference($child->id), 'status' => $child->status->label()]) }}
                    </flux:link>
                @endforeach

                @foreach (['error' => __('common.error'), 'input' => __('common.input'), 'output' => __('common.output')] as $part => $label)
                    @php($value = $this->part($step, $part))
                    @php($settings = $part === 'input' ? $this->settingsOf($step) : null)
                    @if ($part === 'input' && $value !== null && $value !== [])
                        <div x-data="{ written: false }" wire:key="step-input-{{ $step->id }}">
                            <div class="mt-4 mb-1 flex items-center justify-between gap-3">
                                <flux:heading size="sm">{{ $label }}</flux:heading>
                                <flux:field variant="inline">
                                    <flux:checkbox x-model="written" :disabled="$settings === null" data-test="step-input-toggle" />
                                    <flux:label class="text-xs font-normal text-zinc-500 dark:text-zinc-400">{{ __('runs.show.show_placeholders') }}</flux:label>
                                </flux:field>
                            </div>
                            <div x-show="! written">
                                @include('partials.json-viewer', ['json' => $this->json($value), 'label' => $label, 'test' => 'step-input'])
                            </div>
                            @if ($settings !== null)
                                <div x-show="written" style="display: none">
                                    @include('partials.json-viewer', ['json' => $this->json($settings), 'label' => $label, 'test' => 'step-settings'])
                                </div>
                            @endif
                        </div>
                        @include('partials.run-files', ['value' => $value, 'key' => $part])
                    @elseif ($value !== null && $value !== [])
                        <flux:heading size="sm" class="mt-4 mb-1">{{ $label }}</flux:heading>
                        @if ($part === 'error')
                            <pre class="max-h-80 overflow-auto rounded-lg whitespace-pre-wrap break-words bg-zinc-50 p-3 text-xs text-red-600 dark:bg-zinc-800 dark:text-red-400" data-test="step-error">{{ $this->json($value) }}</pre>
                        @else
                            @include('partials.json-viewer', ['json' => $this->json($value), 'label' => $label, 'test' => "step-{$part}"])
                        @endif
                        @include('partials.run-files', ['value' => $value, 'key' => $part])
                    @endif
                @endforeach
            @else
                <flux:heading class="mb-3">{{ __('runs.show.steps') }}</flux:heading>

                @if ($execution->input)
                    <details class="mb-4">
                        <summary class="cursor-pointer text-sm text-zinc-500">{{ __('runs.show.trigger_input') }}</summary>
                        <div class="mt-2">
                            @include('partials.json-viewer', ['json' => $this->json($execution->input), 'label' => __('runs.show.trigger_input'), 'maxHeight' => 240])
                        </div>
                        @include('partials.run-files', ['value' => $execution->input, 'key' => 'trigger'])
                    </details>
                @endif

                @php($variables = $this->variables())
                @if ($variables)
                    <details class="mb-4" open data-test="run-variables">
                        <summary class="cursor-pointer text-sm text-zinc-500">{{ __('runs.show.variables') }}</summary>
                        <dl class="mt-2 divide-y divide-zinc-200 rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                            @foreach ($variables as $variable)
                                <div class="px-3 py-2" wire:key="variable-{{ $variable['name'] }}">
                                    <dt class="flex items-baseline gap-2">
                                        <span class="truncate font-mono text-sm">{{ $variable['name'] }}</span>
                                        <span class="shrink-0 text-xs text-zinc-500 dark:text-zinc-400">{{ $variable['type'] }}</span>
                                    </dt>
                                    <dd><pre class="mt-1 max-h-32 overflow-auto whitespace-pre-wrap break-words font-mono text-xs">{{ $variable['value'] === '' ? __('runs.show.empty_value') : $variable['value'] }}</pre></dd>
                                </div>
                            @endforeach
                        </dl>
                    </details>
                @endif

                <div class="divide-y divide-zinc-200 rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                    @forelse ($this->steps as $step)
                        <button type="button" wire:key="step-{{ $step->id }}" wire:click="selectStep({{ $step->id }})" data-test="step-row"
                            class="flex w-full items-center gap-2 px-3 py-2 text-start text-sm hover:bg-zinc-50 dark:hover:bg-zinc-800">
                            <span class="min-w-0 flex-1">
                                <span class="block truncate font-medium">{{ $this->nodeNames[$step->node_id] ?? $step->node_id }}</span>
                                <span class="block truncate text-xs text-zinc-500">
                                    {{ $this->typeLabel($step) }}
                                    @if ($step->attempt > 1) · {{ __('runs.show.attempt_n_2', ['n' => $step->attempt]) }} @endif
                                    @if ($iteration = \App\Engine\Editor\RunCanvas::iterationLabel($step)) · {{ $iteration }} @endif
                                </span>
                            </span>
                            <flux:badge size="sm" :color="$step->status->color()">{{ $step->status->label() }}</flux:badge>
                        </button>
                    @empty
                        <div class="p-6 text-center text-sm text-zinc-500">{{ match ($execution->status) {
                            \App\Enums\ExecutionStatus::Skipped => __('runs.show.skipped_because_another_run_was'),
                            \App\Enums\ExecutionStatus::Queued => __('runs.show.queued_behind_run_limit'),
                            default => __('runs.show.no_steps_yet'),
                        } }}</div>
                    @endforelse
                </div>

                @if ($this->notRun)
                    <flux:heading size="sm" class="mt-6 mb-1">{{ $execution->isUnfinished() ? __('runs.show.not_reached_yet') : __('common.not_run') }}</flux:heading>
                    <flux:text class="text-sm" data-test="not-run">{{ collect($this->notRun)->map(fn ($id) => $this->nodeNames[$id])->join(', ') }}</flux:text>
                @endif

                @if ($execution->output !== null && $execution->status === \App\Enums\ExecutionStatus::Complete)
                    <flux:heading size="sm" class="mt-6 mb-1">{{ __('runs.show.run_output') }}</flux:heading>
                    @include('partials.json-viewer', ['json' => $this->json($execution->output), 'label' => __('runs.show.run_output'), 'maxHeight' => 240])
                @endif
            @endif
        </aside>
    </div>
</div>
