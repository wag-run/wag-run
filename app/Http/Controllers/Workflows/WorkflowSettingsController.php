<?php

namespace App\Http\Controllers\Workflows;

use App\Engine\Graph\GraphVariable;
use App\Engine\Graph\VariableValidator;
use App\Engine\RunVariables;
use App\Enums\ConcurrencyPolicy;
use App\Enums\ValueType;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Services\DataStore;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * The workflow's own settings, shown while no node is selected, and its
 * variables.
 */
class WorkflowSettingsController extends EditorController
{
    /**
     * Save the workflow settings form. Turning the workflow on or off is
     * part of it, and needs permission to publish: off, its triggers, the
     * API, and other workflows cannot start it, though runs from the editor
     * still can. Settings someone else changed since the form loaded are
     * not saved over.
     */
    public function update(Request $request, Workspace $workspace, Workflow $workflow): RedirectResponse
    {
        Gate::authorize('edit-workflows', $workspace);

        if (session($this->sessionKey($workflow, 'settings'), $this->fingerprintSettings($workflow)) !== $this->fingerprintSettings($workflow)) {
            Inertia::flash('settingsChanged', true);

            return $this->backToEditor($workflow->workspace, $workflow);
        }

        $enabled = $request->boolean('enabled', $workflow->is_enabled);

        if ($enabled !== $workflow->is_enabled) {
            Gate::authorize('publish-workflows', $workspace);
        }

        $customRetention = $request->boolean('customRetention');
        $customRunLimit = $request->boolean('customRunLimit');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'concurrency' => ['required', Rule::enum(ConcurrencyPolicy::class)],
            'retentionDays' => [$customRetention ? 'required' : 'nullable', 'integer', 'min:1', 'max:3650'],
            'maxRunsPerMinute' => [$customRunLimit ? 'required' : 'nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $workflow->fill([
            'name' => $validated['name'],
            'description' => ($validated['description'] ?? null) ?: null,
            'concurrency' => $validated['concurrency'],
            'retention_days' => $customRetention ? (int) $validated['retentionDays'] : null,
            'max_runs_per_minute' => $customRunLimit ? (int) $validated['maxRunsPerMinute'] : null,
        ]);

        $workflow->forceFill(['is_enabled' => $enabled]);

        if ($workflow->isDirty()) {
            $changed = array_keys($workflow->getDirty());
            $workflow->save();

            if (in_array('is_enabled', $changed, true)) {
                Audit::record($enabled ? 'workflow.enabled' : 'workflow.disabled', $workflow, $workspace);
                $changed = array_values(array_diff($changed, ['is_enabled']));
            }

            if ($changed !== []) {
                Audit::record('workflow.settings_updated', $workflow, $workspace, ['changed' => $changed]);
            }
        }

        session()->put($this->sessionKey($workflow, 'settings'), $this->fingerprintSettings($workflow));
        Inertia::flash('toast', ['text' => __('workflows.edit.workflow_settings_saved'), 'variant' => 'success']);

        return $this->backToEditor($workflow->workspace, $workflow);
    }

    /**
     * Load the settings form again, after someone else changed them.
     */
    public function reload(Workspace $workspace, Workflow $workflow): RedirectResponse
    {
        session()->put($this->sessionKey($workflow, 'settings'), $this->fingerprintSettings($workflow));

        return $this->backToEditor($workflow->workspace, $workflow);
    }

    /**
     * Declare a variable. It is saved with the draft, so it joins undo and
     * takes effect when the workflow is published.
     */
    public function storeVariable(Request $request, Workspace $workspace, Workflow $workflow): RedirectResponse
    {
        return $this->saveVariable($request, $workflow, null);
    }

    /**
     * Change a variable's type and starting value.
     */
    public function updateVariable(Request $request, Workspace $workspace, Workflow $workflow, string $name): RedirectResponse
    {
        abort_unless(isset($workflow->draft()->variables[$name]), 404);

        return $this->saveVariable($request, $workflow, $name);
    }

    public function destroyVariable(Workspace $workspace, Workflow $workflow, string $name): RedirectResponse
    {
        Gate::authorize('edit-workflows', $workspace);

        $this->save($workflow, $workflow->draft()->withoutVariable($name));

        return $this->backToEditor($workflow->workspace, $workflow);
    }

    protected function saveVariable(Request $request, Workflow $workflow, ?string $editing): RedirectResponse
    {
        Gate::authorize('edit-workflows', $workflow->workspace);

        $graph = $workflow->draft();
        $adding = $editing === null;

        $request->validate([
            'variableForm.name' => $adding
                ? ['required', 'string', 'max:'.DataStore::KEY_MAX_LENGTH, 'regex:'.DataStore::KEY_PATTERN, Rule::notIn(array_keys($graph->variables))]
                : [],
            'variableForm.type' => ['required', Rule::enum(ValueType::class)],
            'variableForm.value' => ['nullable', 'string', 'max:'.RunVariables::STARTING_VALUE_MAX_LENGTH],
        ], [
            'variableForm.name.regex' => __('common.use_letters_numbers_and_underscores'),
            'variableForm.name.not_in' => __('workflows.edit.variable_name_taken'),
        ], [
            'variableForm.name' => __('common.name'),
            'variableForm.type' => __('common.type'),
            'variableForm.value' => __('workflows.edit.starting_value'),
        ]);

        $form = (array) $request->input('variableForm');

        if ($adding && count($graph->variables) >= (int) config('workflows.variables.max_count')) {
            throw ValidationException::withMessages(['variableForm.name' => __('workflows.editor.too_many_variables', ['max' => (int) config('workflows.variables.max_count')])]);
        }

        $variable = new GraphVariable($adding ? (string) $form['name'] : $editing, (string) $form['type'], (string) ($form['value'] ?? ''));
        $problems = app(VariableValidator::class)->startingValueProblems($variable);

        if ($problems !== []) {
            throw ValidationException::withMessages(['variableForm.value' => $problems[0]]);
        }

        if ($this->save($workflow, $graph->withVariable($variable))) {
            Inertia::flash('variableSaved', true);
        }

        return $this->backToEditor($workflow->workspace, $workflow);
    }
}
