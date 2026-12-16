<?php

namespace App\Http\Controllers\Forms;

use App\Engine\Engine;
use App\Enums\WorkspaceRole;
use App\Http\Controllers\Controller;
use App\Models\WorkflowTrigger;
use App\Services\Assignments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A Form trigger's public page: its fields, and a run of the workflow for
 * each response. A members-only form asks for a sign-in and takes responses
 * from the workspace's members, guests excepted.
 */
class FormController extends Controller
{
    public function show(Request $request, string $key): Response|RedirectResponse
    {
        $trigger = $this->trigger($key);

        if ($this->membersOnly($trigger) && ! $this->canSubmit($request, $trigger)) {
            abort_if($request->user() !== null, 403);

            return redirect()->route('login');
        }

        $config = $trigger->config();

        return Inertia::render('public/form', [
            'title' => __('forms.show.title'),
            'heading' => $config['title'] ?? __('forms.show.form'),
            'description' => $config['description'] ?? '',
            'successMessage' => $config['success_message'] ?? __('forms.show.thanks_your_response_was_submitted'),
            'accepting' => $this->isAccepting($trigger),
            'fields' => $this->fields($trigger),
            'submitUrl' => route('forms.submit', $key),
        ]);
    }

    public function submit(Request $request, string $key, Engine $engine): RedirectResponse
    {
        $trigger = $this->trigger($key);
        abort_unless($this->canSubmit($request, $trigger), 403);

        if (! $this->isAccepting($trigger)) {
            return back();
        }

        $rules = [];
        $attributes = [];
        foreach ($this->fields($trigger) as $field) {
            $rules["values.{$field['name']}"] = Assignments::rulesFor($field);
            $attributes["values.{$field['name']}"] = $field['label'] ?? $field['name'];
        }

        $validated = Validator::make($request->all(), $rules, [], $attributes)->validate();
        $values = Assignments::castValues($this->fields($trigger), $validated['values'] ?? [], $trigger->workflow->workspace);

        $engine->start($trigger->workflow, [
            'values' => $values,
            'submitted_at' => now()->toIso8601String(),
            'submitted_by' => $request->user()?->id,
        ], user: $request->user(), triggerType: 'form', triggerNodeId: $trigger->node_id);

        Inertia::flash('submitted', true);

        return back();
    }

    protected function trigger(string $key): WorkflowTrigger
    {
        $trigger = WorkflowTrigger::query()
            ->where('type', WorkflowTrigger::FORM)
            ->where('key', $key)
            ->whereHas('workflow', fn ($query) => $query->whereNotNull('published_version_id'))
            ->with('workflow.publishedVersion', 'workflow.workspace')
            ->first();

        abort_if($trigger === null, 404);

        return $trigger;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function fields(WorkflowTrigger $trigger): array
    {
        return array_values(array_filter((array) ($trigger->config()['fields'] ?? []), fn ($field) => is_array($field) && filled($field['name'] ?? null)));
    }

    protected function membersOnly(WorkflowTrigger $trigger): bool
    {
        return ($trigger->config()['access'] ?? 'public') === 'members';
    }

    protected function canSubmit(Request $request, WorkflowTrigger $trigger): bool
    {
        if (! $this->membersOnly($trigger)) {
            return true;
        }

        $role = $request->user()?->roleIn($trigger->workflow->workspace);

        return $role !== null && $role !== WorkspaceRole::Guest;
    }

    /**
     * Whether the form takes responses: not while its workflow is disabled.
     */
    protected function isAccepting(WorkflowTrigger $trigger): bool
    {
        return (bool) $trigger->workflow->is_enabled;
    }
}
