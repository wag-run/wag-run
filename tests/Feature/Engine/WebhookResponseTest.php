<?php

namespace Tests\Feature\Engine;

use App\Engine\Engine;
use App\Enums\ExecutionStatus;
use App\Models\Execution;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Services\WebhookResponses;
use App\Services\Workflows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class WebhookResponseTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerFixtureNodes();
        Sleep::fake(syncWithCarbon: true);
    }

    /**
     * Publish a workflow whose "hook" Webhook trigger waits for its response,
     * and return the hook's URL.
     *
     * @param  array<string, string|array{0: string, 1?: array<string, mixed>}>  $nodes
     * @param  list<string>  $edges
     * @param  array<string, mixed>  $trigger
     */
    private function hook(array $nodes, array $edges, array $trigger = []): string
    {
        $workflow = Workflow::factory()->for(Workspace::factory())->create(['draft_graph' => $this->graph(
            ['hook' => ['core.webhook_trigger', ['method' => 'POST', 'verification' => 'none', 'respond' => 'wait', ...$trigger]], ...$nodes],
            $edges,
        )]);
        app(Workflows::class)->publish($workflow);

        return route('webhooks.receive', $workflow->triggers()->sole()->key);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function respond(array $config = []): array
    {
        return ['core.respond_to_webhook', ['status' => 200, 'body_type' => 'json', 'body' => '{"ok": true}', ...$config]];
    }

    private function theRun(): Execution
    {
        return Execution::query()->sole();
    }

    /**
     * What the run's cache key holds: its state, and an answer not yet sent.
     *
     * @return array{state: string, response?: string}|null
     */
    private function keyFor(Execution $execution): ?array
    {
        return Cache::get("webhook-response:{$execution->id}");
    }

    private function pausedRun(): Execution
    {
        return $this->runWorkflow($this->publishedWorkflow($this->graph(['start' => 'start', 'later' => ['pause', ['minutes' => 60]]], ['start->later'])));
    }

    public function test_a_run_queued_behind_the_run_limit_answers_202_at_once_and_its_respond_node_later_answers_no_one(): void
    {
        $url = $this->hook(['reply' => $this->respond()], ['hook->reply']);
        Workflow::query()->sole()->update(['max_runs_per_minute' => 1]);
        $this->postJson($url)->assertOk();

        $this->postJson($url)->assertAccepted()->assertJsonPath('status', 'queued');

        $queued = Execution::query()->where('status', ExecutionStatus::Queued)->sole();
        $this->assertSame(['state' => WebhookResponses::CLOSED], $this->keyFor($queued));

        $this->travel(61)->seconds();
        $this->artisan('workflows:start-queued-runs')->assertSuccessful();

        $this->assertSame(WebhookResponses::NOT_WAITING, $this->stepFor($queued, 'reply')->output['reason']);
    }

    public function test_the_caller_gets_the_respond_nodes_answer_and_the_run_carries_on(): void
    {
        $url = $this->hook(
            ['reply' => $this->respond(['status' => 201, 'headers' => ['X-Order' => '{{ trigger.body.order }}'], 'body' => '{"order": "{{ trigger.body.order }}"}']), 'after' => 'emit'],
            ['hook->reply', 'reply->after'],
        );

        $response = $this->postJson($url, ['order' => 'A-17']);

        $response->assertStatus(201)
            ->assertHeader('X-Order', 'A-17')
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeader('Content-Security-Policy', 'sandbox')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame('{"order": "A-17"}', $response->getContent());

        $run = $this->theRun();
        $this->assertSame(ExecutionStatus::Complete, $run->status);
        $this->assertSame(['sent' => true, 'status' => 201], $this->stepFor($run, 'reply')->output);
        $this->assertContains('after', $this->nodesRun($run));
        $this->assertSame(['state' => WebhookResponses::RESPONDED], $this->keyFor($run), 'A delivered answer is cleared.');
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string|null}>
     */
    public static function bodyTypes(): array
    {
        return [
            'text' => [['body_type' => 'text', 'body' => 'Got {{ trigger.body.order }}'], 'Got A-17', 'text/plain; charset=UTF-8'],
            'html' => [['body_type' => 'html', 'body' => '<p>{{ trigger.body.order }}</p>'], '<p>A-17</p>', 'text/html; charset=UTF-8'],
            'none' => [['body_type' => 'none', 'body' => 'ignored'], '', null],
            'a header sets the type' => [['body_type' => 'text', 'body' => 'a,b', 'headers' => ['content-type' => 'text/csv']], 'a,b', 'text/csv; charset=utf-8'],
            'a redirect' => [['status' => 302, 'body_type' => 'none', 'headers' => ['Location' => 'https://example.com/thanks']], '', null],
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    #[DataProvider('bodyTypes')]
    public function test_each_body_type_is_sent_with_its_content_type(array $config, string $body, ?string $type): void
    {
        $url = $this->hook(['reply' => $this->respond($config)], ['hook->reply']);

        $response = $this->postJson($url, ['order' => 'A-17']);

        $this->assertSame($body, $response->getContent());
        $this->assertSame($config['status'] ?? 200, $response->getStatusCode());
        $this->assertSame($config['headers']['Location'] ?? null, $response->headers->get('Location'));

        if ($type !== null) {
            $this->assertSame($type, $response->headers->get('Content-Type'));
        }
    }

    public function test_after_the_timeout_the_caller_gets_202_and_a_later_respond_node_sends_nothing(): void
    {
        $url = $this->hook(['soon' => ['pause', ['minutes' => 0]], 'reply' => $this->respond()], ['hook->soon', 'soon->reply']);

        $this->postJson($url, ['order' => 'A-17'])
            ->assertAccepted()
            ->assertJson(['execution_id' => $this->theRun()->id, 'status' => 'waiting']);

        // Every 100 ms for the first 2 seconds, then every 250 ms.
        Sleep::assertSlept(fn () => true, 20 + 112);
        $this->assertSame(['state' => WebhookResponses::CLOSED], $this->keyFor($this->theRun()));

        $this->sweep();

        $this->assertSame(['sent' => false, 'status' => 200, 'reason' => WebhookResponses::NOT_WAITING], $this->stepFor($this->theRun(), 'reply')->output);
    }

    public function test_the_first_of_two_respond_nodes_wins(): void
    {
        $url = $this->hook(
            ['split' => 'fork', 'one' => $this->respond(['status' => 201]), 'two' => $this->respond(['status' => 202])],
            ['hook->split', 'split:a->one', 'split:b->two'],
        );

        $status = $this->postJson($url)->getStatusCode();

        $outputs = collect(['one', 'two'])->mapWithKeys(fn (string $node) => [$node => $this->stepFor($this->theRun(), $node)->output]);
        $winner = $outputs->filter(fn (array $output) => $output['sent'])->keys()->sole();
        $loser = $winner === 'one' ? 'two' : 'one';
        $this->assertSame($outputs[$winner]['status'], $status);
        $this->assertSame(WebhookResponses::ALREADY_RESPONDED, $outputs[$loser]['reason']);
    }

    public function test_a_run_that_ends_without_responding_answers_with_its_status_only(): void
    {
        $url = $this->hook(['work' => ['emit', ['value' => 'private output']]], ['hook->work']);

        $response = $this->postJson($url)->assertOk();

        $this->assertSame(['execution_id' => $this->theRun()->id, 'status' => 'complete'], $response->json());
    }

    public function test_a_run_that_fails_before_responding_answers_500(): void
    {
        $url = $this->hook(['boom' => ['stop', ['status' => 'failed']], 'reply' => $this->respond()], ['hook->boom', 'boom->reply']);

        $this->postJson($url)
            ->assertStatus(500)
            ->assertExactJson(['execution_id' => $this->theRun()->id, 'status' => 'failed']);
    }

    public function test_a_run_waiting_on_a_person_gives_the_202_without_holding_the_request(): void
    {
        $url = $this->hook(['approve' => 'ask', 'reply' => $this->respond()], ['hook->approve', 'approve->reply']);

        $this->postJson($url)->assertAccepted()->assertJson(['status' => 'waiting']);

        Sleep::assertNeverSlept();
        app(Engine::class)->respond($this->stepFor($this->theRun(), 'approve'), ['answer' => 'yes']);
        $this->assertSame(WebhookResponses::NOT_WAITING, $this->stepFor($this->theRun(), 'reply')->output['reason']);
    }

    public function test_a_run_waiting_on_a_timer_past_the_deadline_gives_the_202_at_once(): void
    {
        $url = $this->hook(['later' => ['pause', ['minutes' => 5]], 'reply' => $this->respond()], ['hook->later', 'later->reply']);

        $this->postJson($url)->assertAccepted();

        Sleep::assertNeverSlept();
    }

    public function test_with_no_wait_slot_free_the_caller_gets_the_202_straight_away(): void
    {
        config(['workflows.webhooks.max_waiting' => 0]);
        $url = $this->hook(['soon' => ['pause', ['minutes' => 0]], 'reply' => $this->respond()], ['hook->soon', 'soon->reply']);

        $this->postJson($url)->assertAccepted();

        Sleep::assertNeverSlept();
        $this->sweep();
        $this->assertSame(WebhookResponses::NOT_WAITING, $this->stepFor($this->theRun(), 'reply')->output['reason']);
    }

    public function test_held_requests_take_the_free_slots_and_give_them_back(): void
    {
        config(['workflows.webhooks.max_waiting' => 2]);
        $responses = app(WebhookResponses::class);

        $first = $responses->claimSlot();
        $second = $responses->claimSlot();

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertNull($responses->claimSlot());

        $first->release();
        $this->assertNotNull($responses->claimSlot());
    }

    public function test_an_answer_that_lands_as_the_caller_stops_waiting_is_still_sent(): void
    {
        config(['workflows.webhooks.max_waiting' => 0]);
        $url = $this->hook(['reply' => $this->respond(['status' => 201])], ['hook->reply']);

        // With no slot the request closes the run at once, but here the run
        // has already answered by then, so close() finds and sends it.
        $this->postJson($url)->assertStatus(201);

        $this->assertSame(['sent' => true, 'status' => 201], $this->stepFor($this->theRun(), 'reply')->output);
    }

    public function test_once_closed_the_run_cannot_answer_and_once_answered_it_cannot_be_closed(): void
    {
        $responses = app(WebhookResponses::class);
        $closed = $this->pausedRun();
        $answered = $this->pausedRun();
        $answer = ['status' => 200, 'headers' => [], 'body' => 'hi'];

        $this->assertNull($responses->close($closed));
        $this->assertSame(WebhookResponses::NOT_WAITING, $responses->respond($closed, $answer));

        $this->assertNull($responses->respond($answered, $answer));
        $this->assertSame($answer, $responses->close($answered));
        $this->assertNull($responses->close($answered), 'An answer is handed over only once.');
    }

    public function test_an_answer_that_lands_after_the_run_ended_is_still_sent_once(): void
    {
        $responses = app(WebhookResponses::class);
        $execution = $this->pausedRun();
        app(Engine::class)->cancel($execution);
        $responses->respond($execution, ['status' => 201, 'headers' => [], 'body' => 'late']);

        $this->assertSame('late', $responses->wait($execution)['body']);
        $this->assertNull($responses->close($execution), 'An answer is handed over only once.');
    }

    public function test_a_run_cancelled_before_answering_closes_so_no_later_answer_lands(): void
    {
        $responses = app(WebhookResponses::class);
        $execution = $this->pausedRun();
        app(Engine::class)->cancel($execution);

        $this->assertSame(500, $responses->wait($execution)['status']);
        $this->assertSame(WebhookResponses::NOT_WAITING, $responses->respond($execution, ['status' => 200, 'headers' => [], 'body' => 'too late']));
    }

    public function test_a_skipped_run_is_answered_with_the_202_as_before(): void
    {
        $url = $this->hook(['later' => ['pause', ['minutes' => 60]], 'reply' => $this->respond()], ['hook->later', 'later->reply']);
        Workflow::query()->update(['concurrency' => 'skip']);

        $this->postJson($url)->assertAccepted()->assertJson(['status' => 'waiting']);
        $this->postJson($url)->assertAccepted()->assertJson(['status' => 'skipped']);
    }

    public function test_an_answer_nobody_collected_expires_and_an_old_run_cannot_answer(): void
    {
        $responses = app(WebhookResponses::class);
        $execution = $this->pausedRun();
        $responses->respond($execution, ['status' => 200, 'headers' => [], 'body' => 'uncollected']);
        $this->assertStringNotContainsString('uncollected', json_encode($this->keyFor($execution)), 'The answer is kept encrypted.');

        $this->travel(WebhookResponses::KEEP_MINUTES + 1)->minutes();

        $this->assertNull($this->keyFor($execution));
        $this->assertSame(WebhookResponses::NOT_WAITING, $responses->respond($execution, ['status' => 200, 'headers' => [], 'body' => 'again']));
        $this->assertNull($this->keyFor($execution), 'A run past the caller window adds nothing.');
    }

    public function test_the_sweep_deletes_expired_keys_from_a_database_cache(): void
    {
        config(['cache.default' => 'database']);
        $responses = app(WebhookResponses::class);
        $stale = $this->pausedRun();
        $responses->close($stale);
        $this->travel(WebhookResponses::KEEP_MINUTES + 1)->minutes();
        $fresh = $this->pausedRun();
        $responses->close($fresh);

        $this->sweep();

        $this->assertSame([Cache::getStore()->getPrefix()."webhook-response:{$fresh->id}"], DB::table('cache')->where('key', 'like', '%webhook-response:%')->pluck('key')->all());
    }

    public function test_requests_refused_before_a_run_starts_are_answered_as_before(): void
    {
        $url = $this->hook(['reply' => $this->respond()], ['hook->reply']);
        $verified = $this->hook(['reply' => $this->respond()], ['hook->reply'], ['verification' => 'token', 'secret' => 'missing']);

        $this->getJson($url)->assertStatus(405);
        $this->postJson($verified)->assertForbidden();

        config(['workflows.runs.max_queued' => 0]);
        Workflow::query()->update(['max_runs_per_minute' => 1]);
        $this->postJson($url)->assertOk();
        $this->postJson($url)->assertTooManyRequests();

        Workflow::query()->update(['is_enabled' => false]);
        $this->postJson($url)->assertStatus(409);
        Sleep::assertNeverSlept();
    }
}
