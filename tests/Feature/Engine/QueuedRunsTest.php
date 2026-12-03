<?php

namespace Tests\Feature\Engine;

use App\Engine\Engine;
use App\Engine\Redactor;
use App\Enums\ConcurrencyPolicy;
use App\Enums\ExecutionStatus;
use App\Models\Execution;
use App\Models\Workflow;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\RunsWorkflows;
use Tests\Fixtures\Nodes\Capture;
use Tests\TestCase;

class QueuedRunsTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerFixtureNodes();
        Capture::$seen = [];
    }

    /**
     * A workflow allowed $perMinute runs a minute, whose "grab" step records
     * the session_id each run was started with.
     */
    private function limitedWorkflow(int $perMinute, ConcurrencyPolicy $policy = ConcurrencyPolicy::Allow, ?Workspace $workspace = null): Workflow
    {
        return Workflow::factory()
            ->for($workspace ?? Workspace::factory())
            ->concurrency($policy)
            ->published($this->graph(['start' => 'start', 'grab' => ['capture', ['value' => '{{ trigger.session_id }}']]], ['start->grab']))
            ->create(['max_runs_per_minute' => $perMinute]);
    }

    /**
     * A workflow allowed $perMinute runs a minute, whose runs wait until
     * cancelled.
     */
    private function waitingWorkflow(int $perMinute, ConcurrencyPolicy $policy): Workflow
    {
        return Workflow::factory()
            ->for(Workspace::factory())
            ->concurrency($policy)
            ->published($this->graph(['start' => 'start', 'wait' => 'pause'], ['start->wait']))
            ->create(['max_runs_per_minute' => $perMinute]);
    }

    private function startQueuedRunsAMinuteLater(): void
    {
        $this->travel(61)->seconds();

        $this->artisan('workflows:start-queued-runs')->assertSuccessful();
    }

    /**
     * @return list<ExecutionStatus>
     */
    private function statuses(Workflow $workflow): array
    {
        return $workflow->executions()->orderBy('id')->pluck('status')->all();
    }

    public function test_runs_past_the_limit_are_queued_and_start_oldest_first_as_the_limit_frees_up(): void
    {
        $workflow = $this->limitedWorkflow(perMinute: 2);

        $runs = array_map(fn (int $n) => $this->runWorkflow($workflow, ['session_id' => "session-{$n}"]), [1, 2, 3, 4, 5]);

        $this->assertSame([ExecutionStatus::Complete, ExecutionStatus::Complete, ExecutionStatus::Queued, ExecutionStatus::Queued, ExecutionStatus::Queued], $this->statuses($workflow));
        $this->assertNull($runs[2]->started_at);
        $this->assertNull($runs[2]->error);
        $this->assertSame(0, $runs[2]->steps()->count());

        $this->startQueuedRunsAMinuteLater();

        $this->assertSame([ExecutionStatus::Complete, ExecutionStatus::Complete, ExecutionStatus::Complete, ExecutionStatus::Complete, ExecutionStatus::Queued], $this->statuses($workflow));
        $this->assertNotNull($runs[2]->refresh()->started_at);

        $this->startQueuedRunsAMinuteLater();

        $this->assertSame(array_fill(0, 5, ExecutionStatus::Complete), $this->statuses($workflow));
        $this->assertSame(['session-1', 'session-2', 'session-3', 'session-4', 'session-5'], Capture::$seen['grab']);
    }

    public function test_a_queued_run_keeps_its_input_masked_and_its_steps_read_the_real_values_once_it_starts(): void
    {
        $workflow = $this->limitedWorkflow(perMinute: 1);
        $this->runWorkflow($workflow, ['session_id' => 'opaque-session-0001']);

        $queued = $this->runWorkflow($workflow, ['session_id' => 'opaque-session-0002']);

        $this->assertSame(ExecutionStatus::Queued, $queued->status);
        $this->assertSame(['session_id' => Redactor::MASK], $queued->input);

        $this->startQueuedRunsAMinuteLater();

        $this->assertSame(ExecutionStatus::Complete, $queued->refresh()->status);
        $this->assertSame(['opaque-session-0001', 'opaque-session-0002'], Capture::$seen['grab']);
        $this->assertSame(Redactor::MASK, $this->stepFor($queued, 'grab')->output['token']);
    }

    public function test_a_new_run_joins_the_queue_behind_queued_runs_even_when_the_limit_has_room(): void
    {
        $workflow = $this->limitedWorkflow(perMinute: 2);
        foreach ([1, 2, 3] as $n) {
            $this->runWorkflow($workflow, ['session_id' => "session-{$n}"]);
        }
        $this->travel(61)->seconds();

        $late = $this->runWorkflow($workflow, ['session_id' => 'session-4']);

        $this->assertSame(ExecutionStatus::Queued, $late->status);

        $this->artisan('workflows:start-queued-runs')->assertSuccessful();

        $this->assertSame(ExecutionStatus::Complete, $late->refresh()->status);
        $this->assertSame(['session-1', 'session-2', 'session-3', 'session-4'], Capture::$seen['grab']);
    }

    public function test_skip_if_running_applies_when_a_queued_run_starts(): void
    {
        $workflow = $this->waitingWorkflow(perMinute: 1, policy: ConcurrencyPolicy::SkipIfRunning);
        $first = $this->runWorkflow($workflow);
        $queued = $this->runWorkflow($workflow);
        $this->assertSame(ExecutionStatus::Queued, $queued->status);

        $this->startQueuedRunsAMinuteLater();

        $this->assertSame(ExecutionStatus::Waiting, $first->refresh()->status);
        $this->assertSame(ExecutionStatus::Skipped, $queued->refresh()->status);
        $this->assertNotNull($queued->finished_at);
    }

    public function test_cancel_previous_applies_when_a_queued_run_starts_and_leaves_runs_still_queued_alone(): void
    {
        $workflow = $this->waitingWorkflow(perMinute: 1, policy: ConcurrencyPolicy::CancelPrevious);
        $first = $this->runWorkflow($workflow);
        $second = $this->runWorkflow($workflow);
        $third = $this->runWorkflow($workflow);

        $this->startQueuedRunsAMinuteLater();

        $this->assertSame(ExecutionStatus::Cancelled, $first->refresh()->status);
        $this->assertSame(ExecutionStatus::Waiting, $second->refresh()->status);
        $this->assertSame(ExecutionStatus::Queued, $third->refresh()->status);
    }

    public function test_a_run_past_a_full_queue_is_cancelled_with_the_reason(): void
    {
        config(['workflows.runs.max_queued' => 2]);
        $workflow = $this->limitedWorkflow(perMinute: 1);

        $runs = array_map(fn () => $this->runWorkflow($workflow), [1, 2, 3, 4]);

        $this->assertSame([ExecutionStatus::Complete, ExecutionStatus::Queued, ExecutionStatus::Queued, ExecutionStatus::Cancelled], $this->statuses($workflow));
        $this->assertSame(Engine::RUN_LIMIT_REACHED, $runs[3]->error['code']);
        $this->assertStringContainsString('already has 2 runs queued behind its limit of 1 runs a minute', $runs[3]->error['message']);
    }

    public function test_a_step_waiting_on_a_queued_child_run_waits_until_the_child_starts_and_finishes(): void
    {
        $workspace = Workspace::factory()->create();
        $child = $this->limitedWorkflow(perMinute: 1, workspace: $workspace);
        $this->runWorkflow($child);
        $parent = $this->publishedWorkflow($this->graph(
            ['start' => 'start', 'call' => ['call', ['workflow_id' => $child->id]], 'after' => 'emit'],
            ['start->call', 'call->after'],
        ), $workspace);

        $execution = $this->runWorkflow($parent);

        $this->assertSame(ExecutionStatus::Waiting, $execution->status);
        $this->assertSame(ExecutionStatus::Queued, Execution::query()->where('parent_step_id', $this->stepFor($execution, 'call')->id)->sole()->status);

        $this->startQueuedRunsAMinuteLater();

        $this->assertSame(ExecutionStatus::Complete, $execution->refresh()->status);
        $this->assertSame(['start', 'call', 'after'], $this->nodesRun($execution));
    }

    public function test_cancelling_a_run_cancels_the_queued_child_run_it_waits_on(): void
    {
        $workspace = Workspace::factory()->create();
        $child = $this->limitedWorkflow(perMinute: 1, workspace: $workspace);
        $this->runWorkflow($child);
        $execution = $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'start', 'call' => ['call', ['workflow_id' => $child->id]]],
            ['start->call'],
        ), $workspace));

        app(Engine::class)->cancel($execution);

        $this->assertSame(ExecutionStatus::Cancelled, Execution::query()->where('parent_step_id', $this->stepFor($execution, 'call')->id)->sole()->status);
    }

    public function test_a_disabled_workflows_queued_runs_wait_until_it_is_enabled_again(): void
    {
        $workflow = $this->limitedWorkflow(perMinute: 1);
        $this->runWorkflow($workflow);
        $queued = $this->runWorkflow($workflow);
        $workflow->forceFill(['is_enabled' => false])->save();

        $this->startQueuedRunsAMinuteLater();

        $this->assertSame(ExecutionStatus::Queued, $queued->refresh()->status);

        $workflow->forceFill(['is_enabled' => true])->save();
        $this->artisan('workflows:start-queued-runs')->assertSuccessful();

        $this->assertSame(ExecutionStatus::Complete, $queued->refresh()->status);
    }
}
