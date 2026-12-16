<?php

namespace App\Http\Controllers\Workflows;

use App\Http\Controllers\Controller;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Services\ManualRuns;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Running a workflow from the editor: its published version, or a test run
 * of the draft. Both go to the new run, with a full page load while the
 * run's page is still a Livewire one.
 */
class RunController extends Controller
{
    /**
     * Run the published version with the Manual trigger's inputs.
     */
    public function run(Request $request, Workspace $workspace, Workflow $workflow, ManualRuns $runs): Response
    {
        Gate::authorize('run-workflows', $workspace);

        try {
            $execution = $runs->start($workflow->refresh(), $request->user(), (array) ($request->all()['runValues'] ?? []));
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $key) => [$key === 'run' ? 'run' : "runValues.{$key}" => $messages])
                ->all());
        }

        return Inertia::location(route('workspaces.executions.show', [$workspace, $execution]));
    }

    /**
     * Test-run the draft with the Manual trigger's inputs, or with sample
     * data when it starts with another trigger. What stops the draft from
     * running is listed on the editor.
     */
    public function test(Request $request, Workspace $workspace, Workflow $workflow, ManualRuns $runs): Response
    {
        Gate::authorize('edit-workflows', $workspace);
        Gate::authorize('run-workflows', $workspace);

        try {
            $execution = $runs->startTest($workflow->refresh(), $request->user(), (array) ($request->all()['testValues'] ?? []), (string) $request->input('testPayload', ''));
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            if (isset($errors['graph'])) {
                Inertia::flash('testErrors', $errors['graph']);

                return back();
            }

            throw ValidationException::withMessages(collect($errors)
                ->mapWithKeys(fn (array $messages, string $key) => [$key === 'payload' ? 'testPayload' : "testValues.{$key}" => $messages])
                ->all());
        }

        return Inertia::location(route('workspaces.executions.show', [$workspace, $execution]));
    }
}
