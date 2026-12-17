<?php

namespace App\Http\Controllers\Workflows;

use App\Models\Workflow;
use App\Models\WorkflowVersion;
use App\Models\Workspace;
use App\Services\WorkflowInstalls;
use App\Services\Workflows;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Publishing the draft, putting it back to the published version, rolling
 * back to an earlier version, and keeping or cancelling a workflow that was
 * just installed.
 */
class PublishingController extends EditorController
{
    public function publish(Request $request, Workspace $workspace, Workflow $workflow, Workflows $workflows): RedirectResponse
    {
        Gate::authorize('publish-workflows', $workspace);

        if ($this->refusedWhileBehind($workflow)) {
            return $this->backToEditor($workspace, $workflow);
        }

        try {
            $version = $workflows->publish($workflow, $request->user());
        } catch (ValidationException $e) {
            Inertia::flash('publishErrors', $e->errors()['graph'] ?? array_merge(...array_values($e->errors())));

            return $this->backToEditor($workspace, $workflow);
        }

        Inertia::flash('published', true);
        Inertia::flash('toast', ['text' => __('workflows.edit.published_version_n_new_runs', ['n' => $version->number]), 'variant' => 'success']);

        return $this->backToEditor($workspace, $workflow);
    }

    /**
     * Put the draft back to the published version. The discarded draft goes
     * on the undo history, so Undo brings it back.
     */
    public function discard(Workspace $workspace, Workflow $workflow, Workflows $workflows): RedirectResponse
    {
        Gate::authorize('edit-workflows', $workspace);

        if (! $workflow->publishedVersion || ! $workflow->hasUnpublishedChanges() || $this->refusedWhileBehind($workflow)) {
            return $this->backToEditor($workspace, $workflow);
        }

        $this->pushHistory($workflow, 'undo', $workflow->draft()->toArray());
        session()->forget($this->sessionKey($workflow, 'redo'));

        $workflows->discardDraft($workflow);
        $workflow->refresh();
        session()->put($this->sessionKey($workflow, 'seen'), $workflow->draft_revision);

        $selected = session($this->sessionKey($workflow, 'panel'))['node'] ?? null;

        if ($selected !== null && $workflow->draft()->has($selected)) {
            $this->selectNode($workflow, $selected);
        } else {
            $this->deselect($workflow);
        }

        Inertia::flash('published', true);
        Inertia::flash('toast', ['text' => __('workflows.edit.draft_discarded', ['n' => $workflow->publishedVersion->number]), 'variant' => 'success']);

        return $this->backToEditor($workspace, $workflow);
    }

    public function rollback(Request $request, Workspace $workspace, Workflow $workflow, WorkflowVersion $version, Workflows $workflows): RedirectResponse
    {
        Gate::authorize('publish-workflows', $workspace);
        abort_unless($version->workflow_id === $workflow->id, 404);

        if ($this->refusedWhileBehind($workflow)) {
            return $this->backToEditor($workspace, $workflow);
        }

        $published = $workflows->rollback($workflow, $version, $request->user());

        $workflow->refresh();
        session()->put($this->sessionKey($workflow, 'seen'), $workflow->draft_revision);
        $this->deselect($workflow);

        Inertia::flash('published', true);
        Inertia::flash('toast', ['text' => __('workflows.edit.rolled_back_to_version_old', ['old' => $version->number, 'new' => $published->number]), 'variant' => 'success']);

        return redirect()->route('workspaces.workflows.edit', [$workspace, $workflow]);
    }

    /**
     * Keep a workflow that was just installed, and stop asking.
     */
    public function keepInstall(Workspace $workspace, Workflow $workflow, WorkflowInstalls $installs): RedirectResponse
    {
        $installs->forget($workflow);
        Inertia::flash('toast', ['text' => __('workflows.install.workflow_kept'), 'variant' => 'success']);

        return $this->backToEditor($workspace, $workflow);
    }

    /**
     * Cancel the install of a workflow that was just installed, by deleting it.
     */
    public function cancelInstall(Workspace $workspace, Workflow $workflow, Workflows $workflows, WorkflowInstalls $installs): RedirectResponse
    {
        Gate::authorize('edit-workflows', $workspace);

        if (! $installs->isPending($workflow)) {
            return $this->backToEditor($workspace, $workflow);
        }

        $installs->forget($workflow);
        $workflows->delete($workflow);
        Inertia::flash('toast', ['text' => __('workflows.install.install_cancelled')]);

        return redirect()->route('workspaces.workflows', $workspace);
    }
}
