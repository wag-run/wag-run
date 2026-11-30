<?php

namespace App\Services;

use App\Engine\Nodes\Triggers\WebhookTrigger;
use App\Enums\ExecutionStatus;
use App\Enums\StepStatus;
use App\Enums\WaitType;
use App\Models\Execution;
use App\Models\ExecutionStep;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Sleep;

/**
 * Hands a Respond to webhook node's answer to the request that started its
 * run, when the run's Webhook trigger waits for it.
 *
 * The request and the run share only the database, so they meet on the
 * run's own row: response_state, and the encrypted response. The node sets
 * the state to RESPONDED with its response; the request, once it stops
 * waiting, sets it to CLOSED. Each is one conditional update on an empty
 * state, so whichever comes first wins and both sides agree on which it was.
 *
 * A held request keeps a web worker busy, so only a few may wait at once:
 * each takes one of a fixed number of cache locks (a slot), which expire
 * on their own if the request dies.
 */
class WebhookResponses
{
    /**
     * How long a request waits for the run's answer before it gets the 202.
     */
    public const WAIT_SECONDS = 30;

    /**
     * How long a slot is held before it frees itself, a little longer than
     * the wait, so a request that died does not hold one for good.
     */
    public const SLOT_SECONDS = 35;

    /**
     * Minutes an answer may sit undelivered before the sweep clears it.
     */
    public const UNDELIVERED_MINUTES = 5;

    /**
     * A Respond to webhook node answered, and its response is on the row
     * until it is delivered.
     */
    public const RESPONDED = 'responded';

    /**
     * The caller stopped waiting: it was answered with the 202, or never
     * waited at all. A later Respond to webhook node sends nothing.
     */
    public const CLOSED = 'closed';

    /**
     * Why a Respond to webhook node sent nothing.
     */
    public const NOT_WAITING = 'not_waiting';

    public const ALREADY_RESPONDED = 'already_responded';

    public const NO_CALLER = 'no_caller';

    /**
     * Headers a workflow may not set on its answer, in lower case: cookies
     * and site data for the app's own origin, the sandbox the answer is sent
     * in, and
     * headers the server works out itself.
     */
    public const REFUSED_HEADERS = ['set-cookie', 'clear-site-data', 'content-security-policy', 'content-length', 'transfer-encoding', 'connection'];

    /**
     * Whether a caller can be waiting for this run's answer: a live run
     * started by a Webhook trigger set to wait. Test runs, other triggers,
     * and child workflows never have one.
     */
    public function hasCaller(Execution $execution): bool
    {
        if ($execution->is_test || $execution->trigger_type !== 'webhook') {
            return false;
        }

        $trigger = $execution->triggerDetails();

        return $trigger['type'] === WebhookTrigger::type() && WebhookTrigger::waitsForResponse($trigger['config']);
    }

    /**
     * Take one of the slots a waiting request needs, or null when they are
     * all in use. Release it when the request is answered.
     */
    public function claimSlot(): ?Lock
    {
        $slots = max(0, (int) config('workflows.webhooks.max_waiting', 8));

        for ($slot = 0; $slot < $slots; $slot++) {
            $lock = Cache::lock("webhook-wait-slot:{$slot}", self::SLOT_SECONDS);

            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }

    /**
     * Hand over a node's answer. Returns null when it went to the waiting
     * request, else why it did not: NOT_WAITING or ALREADY_RESPONDED.
     *
     * @param  array{status: int, headers: array<string, string>, body: string}  $response
     */
    public function respond(Execution $execution, array $response): ?string
    {
        $updated = Execution::query()
            ->whereKey($execution->id)
            ->whereNull('response_state')
            ->update(['response_state' => self::RESPONDED, 'response' => Crypt::encryptString(json_encode($response, JSON_THROW_ON_ERROR))]);

        if ($updated === 1) {
            return null;
        }

        $state = Execution::query()->whereKey($execution->id)->value('response_state');

        return $state === self::RESPONDED ? self::ALREADY_RESPONDED : self::NOT_WAITING;
    }

    /**
     * Record that the caller stopped waiting. If a node's answer got there
     * first, even an instant before, that answer is returned for sending.
     *
     * @return array{status: int, headers: array<string, string>, body: string}|null
     */
    public function close(Execution $execution): ?array
    {
        $closed = Execution::query()
            ->whereKey($execution->id)
            ->whereNull('response_state')
            ->update(['response_state' => self::CLOSED]);

        return $closed === 1 ? null : $this->take($execution);
    }

    /**
     * Wait for the run's answer: a node's response, or, when the run ends
     * without one, 200 (or 500 if it failed or was cancelled) with only the
     * run's id and status. Null when the caller should get the 202 instead:
     * the wait ran out, or the run is waiting only on people or on timers
     * that end after the wait would.
     *
     * @return array{status: int, headers: array<string, string>, body: string}|null
     */
    public function wait(Execution $execution): ?array
    {
        $started = now();
        $deadline = $started->copy()->addSeconds(self::WAIT_SECONDS);

        while (true) {
            $row = Execution::query()->whereKey($execution->id)->first(['id', 'status', 'response_state']);

            if ($row === null) {
                return null;
            }

            if ($row->response_state === self::RESPONDED) {
                return $this->take($execution);
            }

            if ($row->status->isFinished()) {
                // A step a worker had already claimed can still answer
                // after the run ended; closing settles who was first.
                return $this->close($execution) ?? $this->finished($row);
            }

            if (now()->gte($deadline) || ($row->status === ExecutionStatus::Waiting && $this->waitsPastDeadline($row, $deadline))) {
                return $this->close($execution);
            }

            Sleep::for($started->diffInMilliseconds(now()) < 2000 ? 100 : 250)->milliseconds();
        }
    }

    /**
     * Clear answers that were never delivered, such as one whose request
     * died while it waited.
     */
    public function clearUndelivered(): int
    {
        return Execution::query()
            ->whereNotNull('response')
            ->where('updated_at', '<=', now()->subMinutes(self::UNDELIVERED_MINUTES))
            ->update(['response' => null]);
    }

    /**
     * The answer on the row, cleared so it is sent only once.
     *
     * @return array{status: int, headers: array<string, string>, body: string}|null
     */
    protected function take(Execution $execution): ?array
    {
        $response = Execution::query()->whereKey($execution->id)->where('response_state', self::RESPONDED)->first(['id', 'response'])?->response;

        if ($response === null) {
            return null;
        }

        Execution::query()->whereKey($execution->id)->update(['response' => null]);

        return $response;
    }

    /**
     * What a caller gets from a run that ended without answering. The run's
     * output is left out: what goes back to a caller is the author's choice.
     *
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    protected function finished(Execution $execution): array
    {
        return [
            'status' => $execution->status === ExecutionStatus::Complete ? 200 : 500,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => (string) json_encode(['execution_id' => $execution->id, 'status' => $execution->status->value]),
        ];
    }

    /**
     * Whether nothing can answer before the deadline: every open step that
     * is not a loop or a join (which wait on other steps) waits on a person,
     * or on a timer that ends after the deadline.
     */
    protected function waitsPastDeadline(Execution $execution, CarbonInterface $deadline): bool
    {
        $blocking = ExecutionStep::query()
            ->where('execution_id', $execution->id)
            ->whereIn('status', StepStatus::open())
            ->get(['id', 'status', 'wait_type', 'resume_at'])
            ->reject(fn (ExecutionStep $step) => $step->status === StepStatus::Waiting && in_array($step->wait_type, [WaitType::Loop, WaitType::Join], true));

        return $blocking->isNotEmpty() && $blocking->every(fn (ExecutionStep $step) => $step->status === StepStatus::Waiting && match ($step->wait_type) {
            WaitType::External => true,
            WaitType::Timer => $step->resume_at === null || $step->resume_at->gt($deadline),
            default => false,
        });
    }
}
