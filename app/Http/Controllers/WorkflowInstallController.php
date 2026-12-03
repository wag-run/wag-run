<?php

namespace App\Http\Controllers;

use App\Services\WorkflowInstalls;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Receives a workflow posted from another site for one-click install, see
 * {@see WorkflowInstalls}. Nobody is signed in yet at this point, so it only
 * holds the definition and sends the browser on to install it. It runs
 * without the web middleware: a cross-site POST arrives without the session
 * cookie, and starting a session here would replace it and sign the user out. A form posts
 * the definition as its `workflow` field; other clients can post the
 * definition itself as the request body.
 */
class WorkflowInstallController extends Controller
{
    public function __invoke(Request $request, WorkflowInstalls $installs): RedirectResponse
    {
        $workflow = $request->input('workflow') ?? $request->getContent();
        $json = is_array($workflow) ? json_encode($workflow) : $workflow;

        abort_unless(is_string($json) && $json !== '', 422, __('workflows.install.no_workflow_was_sent'));
        abort_if(strlen($json) > WorkflowInstalls::MAX_BYTES, 413, __('workflows.install.workflow_is_too_large'));

        try {
            $token = $installs->hold($json);
        } catch (ValidationException $exception) {
            abort(422, collect($exception->errors())->flatten()->first());
        }

        return redirect()->route('workflow-installs.show', $token, 303);
    }
}
