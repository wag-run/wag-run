<?php

namespace App\Services;

use App\Enums\ExecutionStatus;
use App\Models\Execution;

/**
 * Hands a run's answer to the MCP tool call or resource read that started
 * it, the way {@see WebhookResponses} hands one to a waiting webhook
 * request: on one cache key per run, where the first of the answer and the
 * caller giving up wins. The two share the same few wait slots, since both
 * hold a web worker while they wait.
 *
 * Unlike a webhook, a call that no Respond to MCP call node answers gets
 * what the run's path ended with once the run completes, or the run's
 * error once it fails: a tool is asked for a result, so the workflow's
 * result is the natural answer.
 *
 * An answer travels in the shape a webhook's does, so the waiting and the
 * key work unchanged: status 200, or 500 for an error, and the content as
 * JSON in the body. answer() makes one and read() takes it apart.
 */
class McpToolResponses extends WebhookResponses
{
    /**
     * The trigger type on a run a call through an MCP server trigger started.
     */
    public const TRIGGER_TYPE = 'mcp';

    /**
     * Whether a caller can be waiting for this run's answer: a live run a
     * call through its MCP server trigger started.
     */
    public function hasCaller(Execution $execution): bool
    {
        return ! $execution->is_test && $execution->trigger_type === self::TRIGGER_TYPE;
    }

    /**
     * An answer to hand over: any text or data, as a result or as an error.
     *
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public static function answer(mixed $content, bool $isError = false): array
    {
        return [
            'status' => $isError ? 500 : 200,
            'headers' => [],
            'body' => (string) json_encode(['content' => $content], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR),
        ];
    }

    /**
     * @param  array{status: int, headers: array<string, string>, body: string}  $answer
     * @return array{content: mixed, is_error: bool}
     */
    public static function read(array $answer): array
    {
        return [
            'content' => json_decode($answer['body'], true)['content'] ?? null,
            'is_error' => $answer['status'] >= 400,
        ];
    }

    /**
     * What a caller gets from a run that ended without answering: what its
     * path ended with (the one last step's output, or each last step's by
     * node id when the path forked), or why it did not complete.
     *
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    protected function finished(Execution $execution): array
    {
        $execution = Execution::query()->findOrFail($execution->id);

        if ($execution->status !== ExecutionStatus::Complete) {
            // A step's error can name internal hosts and addresses: only a
            // caller who is a member, and so signed in, gets to read it.
            $reason = $execution->triggered_by !== null ? ($execution->error['message'] ?? null) : null;

            return self::answer($reason ?? __('mcp_servers.run_ended_as', ['status' => $execution->status->label()]), isError: true);
        }

        $outputs = array_map(fn (mixed $leaf) => is_array($leaf) ? ($leaf['output'] ?? null) : null, $execution->output ?? []);

        return self::answer(count($outputs) === 1 ? array_values($outputs)[0] : $outputs);
    }
}
