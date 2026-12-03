<?php

namespace App\Services;

use App\Engine\Nodes\Triggers\WebhookTrigger;
use App\Enums\ExecutionStatus;
use App\Enums\StepStatus;
use App\Enums\WaitType;
use App\Models\Execution;
use App\Models\ExecutionStep;
use Carbon\CarbonInterface;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Sleep;

/**
 * Hands a Respond to webhook node's answer to the request that started its
 * run, when the run's Webhook trigger waits for it.
 *
 * The request and the run share nothing but the app's database and cache,
 * so they meet on one cache key per run. The node adds its encrypted answer
 * there; the request, once it stops waiting, adds a CLOSED marker. Adding
 * only works while the key is missing, so whichever comes first wins and
 * both sides agree on which it was. This needs a cache that every web and
 * queue process shares (the database, or Redis or Valkey), as the wait
 * slots do.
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
     * How long a run's key is kept. An answer nobody collected is gone
     * after this.
     */
    public const KEEP_MINUTES = 10;

    /**
     * How long after a run is created, when its request came in, a caller
     * can still be waiting for it. Past this a node sends nothing without
     * looking at the key, which may have expired, as it may for a run that
     * was queued a while. Well past the wait, well inside KEEP_MINUTES.
     */
    public const CALLER_WINDOW_MINUTES = 5;

    /**
     * A Respond to webhook node answered. Its response stays on the key
     * until it is delivered.
     */
    public const RESPONDED = 'responded';

    /**
     * The caller stopped waiting: it was answered some other way. A later
     * Respond to webhook node sends nothing.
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
        if ($execution->created_at?->lt(now()->subMinutes(self::CALLER_WINDOW_MINUTES))) {
            return self::NOT_WAITING;
        }

        $answer = ['state' => self::RESPONDED, 'response' => Crypt::encryptString(json_encode($response, JSON_THROW_ON_ERROR))];

        if (Cache::add($this->key($execution), $answer, now()->addMinutes(self::KEEP_MINUTES))) {
            return null;
        }

        return $this->state($execution) === self::RESPONDED ? self::ALREADY_RESPONDED : self::NOT_WAITING;
    }

    /**
     * Record that the caller stopped waiting. If a node's answer got there
     * first, even an instant before, that answer is returned for sending.
     *
     * @return array{status: int, headers: array<string, string>, body: string}|null
     */
    public function close(Execution $execution): ?array
    {
        if (Cache::add($this->key($execution), ['state' => self::CLOSED], now()->addMinutes(self::KEEP_MINUTES))) {
            return null;
        }

        return $this->take($execution);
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
            if ($this->state($execution) === self::RESPONDED) {
                return $this->take($execution);
            }

            $row = Execution::query()->whereKey($execution->id)->first(['id', 'status']);

            if ($row === null) {
                return null;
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
     * Delete expired keys from a database cache, which removes an expired
     * entry only when it is read again, and these never are. Other cache
     * stores expire them on their own.
     */
    public function pruneExpired(): int
    {
        $store = Cache::getStore();

        if (! $store instanceof DatabaseStore) {
            return 0;
        }

        return $store->getConnection()
            ->table((string) config('cache.stores.'.config('cache.default').'.table', 'cache'))
            ->where('key', 'like', $store->getPrefix().'webhook-response:%')
            ->where('expiration', '<=', now()->getTimestamp())
            ->delete();
    }

    protected function key(Execution $execution): string
    {
        return "webhook-response:{$execution->id}";
    }

    /**
     * RESPONDED, CLOSED, or null while nothing has happened yet.
     */
    protected function state(Execution $execution): ?string
    {
        return Cache::get($this->key($execution))['state'] ?? null;
    }

    /**
     * The answer on the key, cleared so it is sent only once. The key stays
     * RESPONDED, so a later node still reports ALREADY_RESPONDED.
     *
     * @return array{status: int, headers: array<string, string>, body: string}|null
     */
    protected function take(Execution $execution): ?array
    {
        $encrypted = Cache::get($this->key($execution))['response'] ?? null;

        if ($encrypted === null) {
            return null;
        }

        Cache::put($this->key($execution), ['state' => self::RESPONDED], now()->addMinutes(self::KEEP_MINUTES));

        return json_decode(Crypt::decryptString($encrypted), true);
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
