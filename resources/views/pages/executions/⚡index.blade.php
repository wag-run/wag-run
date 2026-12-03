<?php

use App\Engine\Engine;
use App\Enums\ExecutionStatus;
use App\Models\Execution;
use App\Models\Workspace;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component {
    use WithPagination;

    public Workspace $workspace;

    #[Url]
    public ?string $workflow = null;

    #[Url]
    public string $status = '';

    /**
     * Refresh the list when a run of this workspace starts, is queued, or
     * changes status.
     *
     * @return array<string, string>
     */
    public function getListeners(): array
    {
        return ['echo-private:workspaces.'.$this->workspace->id.'.executions,.executions.changed' => '$refresh'];
    }

    public function updatedWorkflow(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    /**
     * @return LengthAwarePaginator<int, Execution>
     */
    #[Computed]
    public function executions(): LengthAwarePaginator
    {
        return $this->workspace->executions()
            ->with(['workflow', 'version', 'triggeredBy'])
            ->when($this->workflow, fn ($query) => $query->where('workflow_id', $this->workflow))
            ->when(ExecutionStatus::tryFrom($this->status), fn ($query, ExecutionStatus $status) => $query->where('status', $status))
            ->latest('id')
            ->paginate(25);
    }

    /**
     * @return array<string, string>
     */
    #[Computed]
    public function workflows(): array
    {
        return $this->workspace->workflows()->orderBy('name')->pluck('name', 'id')->all();
    }

    #[Computed]
    public function hasRunsInProgress(): bool
    {
        return $this->executions->getCollection()->contains(fn (Execution $execution) => $execution->isUnfinished());
    }

    #[Computed]
    public function canCancel(): bool
    {
        return Auth::user()->can('cancel-executions', $this->workspace);
    }

    /**
     * Cancel a run that hasn't finished, such as one queued behind its
     * workflow's runs per minute.
     */
    public function cancel(string $id, Engine $engine): void
    {
        $this->authorize('cancel-executions', $this->workspace);

        $execution = $this->workspace->executions()->findOrFail($id);

        if ($execution->isUnfinished()) {
            $engine->cancel($execution, Auth::user());
            Flux::toast(text: __('runs.show.run_cancelled'));
        }

        unset($this->executions);
    }

    public function render()
    {
        return $this->view()->title(__('runs.index.title'));
    }
}; ?>

<section class="w-full" @if ($this->hasRunsInProgress) wire:poll.5s @endif>
    <x-page-heading :heading="__('common.runs')" :subheading="__('runs.index.every_run_of_this_workspace')" />

    @if (session('run_removed'))
        <flux:callout class="mb-4" variant="secondary" icon="information-circle" :heading="__('runs.index.that_run_no_longer_exists')" :text="__('runs.index.runs_are_removed_after_retention')" data-test="run-removed" />
    @endif

    <div class="mb-4 flex flex-wrap gap-3">
        <flux:select wire:model.live="workflow" class="max-w-64" data-test="workflow-filter">
            <flux:select.option value="">{{ __('common.all_workflows') }}</flux:select.option>
            @foreach ($this->workflows as $id => $name)
                <flux:select.option :value="$id">{{ $name }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="status" class="max-w-48">
            <flux:select.option value="">{{ __('runs.index.any_status') }}</flux:select.option>
            @foreach (ExecutionStatus::cases() as $case)
                <flux:select.option :value="$case->value">{{ $case->label() }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    <flux:table :paginate="$this->executions">
        <flux:table.columns>
            <flux:table.column>{{ __('common.run') }}</flux:table.column>
            <flux:table.column>{{ __('common.workflow') }}</flux:table.column>
            <flux:table.column>{{ __('common.status') }}</flux:table.column>
            <flux:table.column>{{ __('runs.index.trigger') }}</flux:table.column>
            <flux:table.column>{{ __('runs.index.started') }}</flux:table.column>
            <flux:table.column>{{ __('runs.index.duration') }}</flux:table.column>
            @if ($this->canCancel)
                <flux:table.column><span class="sr-only">{{ __('common.actions') }}</span></flux:table.column>
            @endif
        </flux:table.columns>
        <flux:table.rows>
            @forelse ($this->executions as $execution)
                <flux:table.row :key="$execution->id">
                    <flux:table.cell>
                        <flux:link :href="route('workspaces.executions.show', [$workspace, $execution])" wire:navigate data-test="run-link">#{{ \App\Models\Execution::reference($execution->id) }}</flux:link>
                    </flux:table.cell>
                    <flux:table.cell>
                        {{ $execution->workflow->name }}
                        <span class="text-xs text-zinc-500">{{ $execution->version->shortLabel() }}</span>
                        @if ($execution->is_test)
                            <flux:badge size="sm" color="violet" class="ms-1" data-test="test-run-badge">{{ __('runs.test') }}</flux:badge>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell><flux:badge size="sm" :color="$execution->status->color()">{{ $execution->status->label() }}</flux:badge></flux:table.cell>
                    <flux:table.cell>
                        {{ __('runs.trigger_types.'.$execution->trigger_type) }}
                        @if ($execution->triggeredBy) <span class="text-xs text-zinc-500">· {{ $execution->triggeredBy->name }}</span> @endif
                    </flux:table.cell>
                    <flux:table.cell>
                        @if ($execution->started_at === null)
                            <span class="text-zinc-500 dark:text-zinc-400">{{ __('runs.queued_time', ['time' => $execution->created_at->diffForHumans()]) }}</span>
                        @else
                            {{ $execution->started_at?->diffForHumans() }}
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>{{ $execution->durationForHumans() }}</flux:table.cell>
                    @if ($this->canCancel)
                        <flux:table.cell align="end">
                            @if ($execution->isUnfinished())
                                <flux:button size="sm" variant="ghost" icon="stop" wire:click="cancel('{{ $execution->id }}')" :aria-label="__('runs.show.cancel_run')" :tooltip="__('runs.show.cancel_run')" data-test="cancel-run-button" />
                            @endif
                        </flux:table.cell>
                    @endif
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell :colspan="$this->canCancel ? 7 : 6" class="text-center text-zinc-500">{{ __('runs.index.no_runs_yet') }}</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</section>
