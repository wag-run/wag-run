<?php

use App\Models\Workspace;
use App\Services\WorkflowInstalls;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

new #[Layout('layouts::auth')] class extends Component {
    #[Locked]
    public string $token = '';

    public string $workspaceId = '';

    /**
     * Install straight away when there is only one workspace to install in;
     * otherwise ask which one.
     */
    public function mount(string $token, WorkflowInstalls $installs): void
    {
        $this->token = $token;

        if (! $this->workflowName) {
            return;
        }

        abort_if($this->workspaces->isEmpty(), 403, __('workflows.install.you_cannot_edit_workflows'));

        $this->workspaceId = (string) $this->workspaces->first()->id;

        if ($this->workspaces->count() === 1) {
            $this->install($installs);
        }
    }

    /**
     * The name of the workflow to install, or null once the link has expired or been used.
     */
    #[Computed]
    public function workflowName(): ?string
    {
        return app(WorkflowInstalls::class)->held($this->token)['name'] ?? null;
    }

    /**
     * @return Collection<int, Workspace>
     */
    #[Computed]
    public function workspaces(): Collection
    {
        return app(WorkflowInstalls::class)->workspacesFor(Auth::user());
    }

    public function install(WorkflowInstalls $installs): void
    {
        $this->validate(['workspaceId' => ['required', 'string']]);

        $workspace = $this->workspaces->firstWhere('id', $this->workspaceId);
        abort_unless($workspace, 403);

        $workflow = $installs->install($this->token, $workspace, Auth::user());

        if (! $workflow) {
            unset($this->workflowName);

            return;
        }

        $this->redirectRoute('workspaces.workflows.edit', [$workspace, $workflow]);
    }

    public function render()
    {
        return $this->view()->title(__('workflows.install.install_workflow'));
    }
}; ?>

<div class="flex flex-col gap-6">
    @if (! $this->workflowName)
        <x-auth-header :title="__('workflows.install.install_link_unavailable')" :description="__('workflows.install.this_install_link_has_expired')" />
        <flux:button :href="route('dashboard')" variant="primary" wire:navigate>{{ __('workflows.install.go_to_dashboard') }}</flux:button>
    @else
        <x-auth-header :title="__('workflows.install.install_name', ['name' => $this->workflowName])" :description="__('workflows.install.choose_a_workspace_for_it')" />

        <form wire:submit="install" class="flex flex-col gap-6">
            <flux:select wire:model="workspaceId" :label="__('workflows.install.workspace')" data-test="install-workspace">
                @foreach ($this->workspaces as $workspace)
                    <flux:select.option :value="$workspace->id">{{ $workspace->name }}</flux:select.option>
                @endforeach
            </flux:select>

            <div class="flex flex-col gap-2">
                <flux:button type="submit" variant="primary" data-test="install-button">{{ __('workflows.install.install') }}</flux:button>
                <flux:button :href="route('dashboard')" variant="ghost" wire:navigate>{{ __('common.cancel') }}</flux:button>
            </div>
        </form>
    @endif
</div>
