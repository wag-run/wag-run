<?php

namespace App\Services;

use App\Engine\Engine;
use App\Enums\ExecutionStatus;
use App\Models\Execution;
use App\Models\User;
use App\Models\WorkflowTrigger;
use App\Support\RunChain;

/**
 * Runs the workflow for one call through its MCP server trigger: a tool
 * call or a read of a resource the workflow answers. The run starts at the
 * trigger, which sends it down that tool's or resource's output, and the
 * caller is held until the run answers (see McpToolResponses), for up to
 * WebhookResponses::WAIT_SECONDS.
 *
 * A run still going after that, such as one waiting on an approval, tells
 * the caller so, with the run's id to follow up on: an assistant can report
 * that, where a silent timeout would have it call again.
 *
 * Signed-in callers start the run themselves, so it acts as them: its
 * steps use their own connections, and it can assign tasks to them.
 */
class McpServerCalls
{
    public function __construct(protected Engine $engine, protected McpToolResponses $responses) {}

    /**
     * @param  'tool'|'resource'  $kind
     * @param  array<string, mixed>  $arguments  the tool's arguments, or the values in the resource's address
     * @param  string|null  $uri  the address read, for a resource
     * @param  User|null  $caller  the signed-in member calling, if the server asks people to sign in
     * @return array{content: mixed, is_error: bool}
     */
    public function call(WorkflowTrigger $trigger, string $kind, string $name, array $arguments, ?string $uri = null, ?User $caller = null): array
    {
        $workflow = $trigger->workflow;

        if (! $workflow->is_enabled) {
            return ['content' => __('webhooks.workflow_is_disabled'), 'is_error' => true];
        }

        // Taken before the run starts: a call nobody can wait for starts nothing.
        $slot = $this->responses->claimSlot();

        if ($slot === null) {
            return ['content' => __('mcp_servers.too_many_calls_waiting'), 'is_error' => true];
        }

        try {
            $execution = $this->engine->start($workflow, array_filter([
                'kind' => $kind,
                'name' => $name,
                'arguments' => $arguments,
                'uri' => $uri,
                'caller' => $caller ? ['user_id' => $caller->id, 'name' => $caller->name, 'email' => $caller->email] : null,
            ], fn (mixed $value) => $value !== null), $caller, McpToolResponses::TRIGGER_TYPE, $trigger->node_id, startedBy: RunChain::from(request()));

            // A queued run starts a minute or more from now, well past the wait.
            if ($execution->status === ExecutionStatus::Queued) {
                $this->responses->close($execution);

                return $this->inProgress($execution, $caller, __('mcp_servers.run_is_queued'));
            }

            $answer = $this->responses->wait($execution);

            return $answer === null
                ? $this->inProgress($execution->refresh(), $caller, __('mcp_servers.run_is_still_going'))
                : McpToolResponses::read($answer);
        } finally {
            $slot->release();
        }
    }

    /**
     * What the caller gets while the run has no answer yet. Members get a
     * link to the run; other callers could not open it.
     *
     * @return array{content: array<string, string>, is_error: false}
     */
    protected function inProgress(Execution $execution, ?User $caller, string $message): array
    {
        return [
            'content' => array_filter([
                'execution_id' => $execution->id,
                'status' => $execution->status->value,
                'message' => $message,
                'url' => $caller ? route('workspaces.executions.show', [$execution->workspace, $execution]) : null,
            ]),
            'is_error' => false,
        ];
    }
}
