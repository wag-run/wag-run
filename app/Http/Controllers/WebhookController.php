<?php

namespace App\Http\Controllers;

use App\Engine\Engine;
use App\Engine\Nodes\Triggers\WebhookTrigger;
use App\Enums\ExecutionStatus;
use App\Models\Execution;
use App\Models\WorkflowTrigger;
use App\Models\Workspace;
use App\Services\WebhookResponses;
use App\Services\WorkflowFiles;
use App\Support\AddressAllowlist;
use App\Support\RunChain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\MimeTypes;

/**
 * Receives requests for webhook triggers and starts the workflow. A
 * disabled workflow refuses verified requests with a 409, starting no run.
 *
 * A trigger set to wait holds the request until the run answers it (see
 * WebhookResponses), if one of the few wait slots is free. Every answer a
 * workflow sets goes out sandboxed: hook addresses share the app's origin,
 * so an HTML answer must not be able to run script as the app.
 */
class WebhookController extends Controller
{
    /**
     * How far, in seconds, a Slack request's timestamp may be from now.
     */
    public const SLACK_TIMESTAMP_TOLERANCE = 300;

    public function __invoke(Request $request, string $key, Engine $engine, WebhookResponses $responses): Response
    {
        $trigger = WorkflowTrigger::query()
            ->where('type', WorkflowTrigger::WEBHOOK)
            ->where('key', $key)
            ->with('workflow.publishedVersion', 'workflow.workspace')
            ->first();

        abort_unless($trigger && $trigger->workflow->publishedVersion, 404);

        $config = $trigger->config();
        $method = strtoupper((string) ($config['method'] ?? 'POST'));

        if ($method !== 'ANY' && $request->method() !== $method) {
            return response()->json(['message' => __('webhooks.method_not_allowed')], 405);
        }

        if (! $this->verified($request, $config, $trigger)) {
            return response()->json(['message' => __('webhooks.request_could_not_be_verified')], 403);
        }

        if (($config['verification'] ?? null) === 'slack' && $challenge = $this->slackChallenge($request)) {
            return $challenge;
        }

        if (! $trigger->workflow->is_enabled) {
            return response()->json(['message' => __('webhooks.workflow_is_disabled')], 409);
        }

        try {
            $payload = $this->payload($request, $trigger->workflow->workspace);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 413);
        }

        $execution = $engine->start($trigger->workflow, $payload, triggerType: 'webhook', triggerNodeId: $trigger->node_id, startedBy: RunChain::from($request));

        if (($execution->error['code'] ?? null) === Engine::RUN_LIMIT_REACHED) {
            return response()->json(['execution_id' => $execution->id, 'status' => $execution->status->value, 'message' => $execution->error['message']], 429, ['Retry-After' => '60']);
        }

        if (! WebhookTrigger::waitsForResponse($config) || $execution->status === ExecutionStatus::Skipped) {
            return $this->accepted($execution);
        }

        // A queued run starts a minute or more from now, well past the
        // wait, so the caller gets the 202 now and the run answers no one.
        if ($execution->status === ExecutionStatus::Queued) {
            $responses->close($execution);

            return $this->accepted($execution);
        }

        // The slot is taken only now, so its lock outlasts the whole wait
        // however long starting the run took.
        $slot = $responses->claimSlot();

        try {
            $answer = $slot === null ? $responses->close($execution) : $responses->wait($execution);

            return $answer === null ? $this->accepted($execution->refresh()) : $this->answer($answer);
        } finally {
            $slot?->release();
        }
    }

    /**
     * Today's answer: the run started, with its id and status.
     */
    protected function accepted(Execution $execution): JsonResponse
    {
        return response()->json(['execution_id' => $execution->id, 'status' => $execution->status->value], 202);
    }

    /**
     * @param  array{status: int, headers: array<string, string>, body: string}  $answer
     */
    protected function answer(array $answer): Response
    {
        $response = new Response($answer['body'], $answer['status']);

        foreach ($answer['headers'] as $name => $value) {
            if (! in_array(strtolower($name), WebhookResponses::REFUSED_HEADERS, true)) {
                $response->headers->set($name, $value);
            }
        }

        $response->headers->set('Content-Security-Policy', 'sandbox');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function verified(Request $request, array $config, WorkflowTrigger $trigger): bool
    {
        $verification = $config['verification'] ?? 'none';

        if ($verification === 'ip') {
            $ip = (string) $request->ip();
            $allowed = AddressAllowlist::parse((string) ($config['allowed_ips'] ?? ''));

            return array_any($allowed, fn (string $entry) => AddressAllowlist::ipMatches($ip, $entry));
        }

        if (! in_array($verification, ['token', 'signature', 'slack'], true)) {
            return true;
        }

        $secret = $trigger->workflow->workspace->secrets()->where('key', $config['secret'] ?? '')->first()?->value;

        if (blank($secret)) {
            return false;
        }

        if ($verification === 'token') {
            $sent = (string) ($request->header($config['header'] ?? '') ?: $request->header('X-Webhook-Token') ?: $request->query('token', ''));

            return $sent !== '' && hash_equals($secret, $sent);
        }

        if ($verification === 'slack') {
            return $this->signedBySlack($request, $secret);
        }

        $sent = (string) $request->header(filled($config['header'] ?? null) ? $config['header'] : 'X-Signature', '');
        $sent = Str::after($sent, 'sha256=');
        $expected = hash_hmac('sha256', $request->getContent(), $secret);

        return $sent !== '' && hash_equals($expected, strtolower($sent));
    }

    /**
     * Slack signs "v0:<timestamp>:<body>" and sends the timestamp in its own
     * header. A timestamp more than five minutes off is refused, so a
     * captured request can't be replayed later.
     */
    protected function signedBySlack(Request $request, string $secret): bool
    {
        $timestamp = (string) $request->header('X-Slack-Request-Timestamp', '');
        $sent = (string) $request->header('X-Slack-Signature', '');

        if (! ctype_digit($timestamp) || abs(now()->getTimestamp() - (int) $timestamp) > self::SLACK_TIMESTAMP_TOLERANCE || ! str_starts_with($sent, 'v0=')) {
            return false;
        }

        $expected = 'v0='.hash_hmac('sha256', 'v0:'.$timestamp.':'.$request->getContent(), $secret);

        return hash_equals($expected, strtolower($sent));
    }

    /**
     * Slack checks an Events API address by sending a challenge it expects
     * back. Answering it here, once the request is verified, lets the
     * address be saved in Slack without starting a run.
     */
    protected function slackChallenge(Request $request): ?JsonResponse
    {
        if (! $request->isJson() || $request->json('type') !== 'url_verification' || ! is_string($request->json('challenge'))) {
            return null;
        }

        return response()->json(['challenge' => $request->json('challenge')]);
    }

    /**
     * What the trigger receives. Uploaded files arrive as files; so does a
     * body that is not text, such as an image posted as is.
     *
     * @return array<string, mixed>
     */
    protected function payload(Request $request, Workspace $workspace): array
    {
        $files = app(WorkflowFiles::class);
        $body = $request->isJson() ? $request->json()->all() : ($request->request->all() ?: $request->getContent());

        if (is_string($body) && $body !== '' && ! mb_check_encoding($body, 'UTF-8')) {
            $type = trim(Str::before((string) $request->header('Content-Type'), ';')) ?: null;
            $body = $files->store($workspace, null, $body, 'body'.($type ? '.'.(MimeTypes::getDefault()->getExtensions($type)[0] ?? 'bin') : ''), $type);
        }

        $uploads = array_map(
            fn (mixed $upload) => is_array($upload)
                ? array_values(array_map(fn (UploadedFile $file) => $files->storeUpload($workspace, null, $file), Arr::flatten($upload)))
                : $files->storeUpload($workspace, null, $upload),
            $request->allFiles(),
        );

        return array_filter([
            'method' => $request->method(),
            'headers' => collect($request->headers->all())
                ->except(['cookie', 'authorization', 'x-webhook-token', 'x-signature', 'x-slack-signature', strtolower(RunChain::HEADER)])
                ->map(fn (array $values) => implode(', ', $values))
                ->all(),
            'query' => $request->query(),
            'body' => $body,
            'files' => $uploads ?: null,
            'ip' => $request->ip(),
        ], fn (mixed $value) => $value !== null);
    }
}
