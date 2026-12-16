<?php

namespace Tests\Feature\Engine;

use App\Engine\Engine;
use App\Enums\ExecutionStatus;
use App\Enums\StepStatus;
use App\Enums\WorkspaceRole;
use App\Models\AuditLog;
use App\Models\Execution;
use App\Models\ExecutionMaskedValue;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Support\HostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use InvalidArgumentException;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class RerunTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    private const JWT = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJhZG1pbiJ9.c2lnbmF0dXJlLXZhbHVl';

    /**
     * How many requests each faked address has answered.
     *
     * @var array<string, int>
     */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerFixtureNodes();
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.215.14'];
            }
        });
        Http::preventStrayRequests();

        // The login answers with a token; the backup is down the first time it is asked.
        Http::fake(function (Request $request) {
            $count = $this->calls[$request->url()] = ($this->calls[$request->url()] ?? 0) + 1;

            return match (true) {
                str_ends_with($request->url(), '/api/tokens') => Http::response(['token' => self::JWT]),
                str_ends_with($request->url(), '/api/backup') => $count === 1 ? Http::response(['error' => 'down'], 500) : Http::response(['ok' => true]),
                default => Http::response(['ok' => true]),
            };
        });
    }

    /**
     * A login whose token the backup after it sends. With $withLogin off, the
     * backup sends nothing secret, so the run masks nothing.
     */
    private function backupWorkflow(bool $withLogin = true, ?Workspace $workspace = null): Workflow
    {
        $backup = ['core.http_request', [
            'url' => 'https://npm.example.com/api/backup',
            'headers' => $withLogin ? ['Authorization' => 'Bearer {{ nodes.npm_login.output.body.token }}'] : [],
        ], ['max_retries' => 0]];

        return $this->publishedWorkflow($this->graph(
            [
                'start' => 'start',
                'npm_login' => $withLogin ? ['core.http_request', ['method' => 'POST', 'url' => 'https://npm.example.com/api/tokens']] : 'emit',
                'backup' => $backup,
                'after' => 'emit',
            ],
            ['start->npm_login', 'npm_login->backup', 'backup->after'],
        ), $workspace);
    }

    private function engine(): Engine
    {
        return $this->app->make(Engine::class);
    }

    public function test_a_failed_run_carries_on_from_the_failed_step_with_the_real_values_earlier_steps_masked(): void
    {
        $this->freezeSecond();
        $execution = $this->runWorkflow($this->backupWorkflow());

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertTrue($execution->real_values_until->eq(now()->addHours(24)));
        $this->assertNull($this->engine()->rerunProblem($execution));

        $this->engine()->rerun($execution);

        $execution->refresh();
        $this->assertSame(ExecutionStatus::Complete, $execution->status);
        $this->assertNull($execution->error);
        $this->assertSame(['start', 'npm_login', 'backup', 'backup', 'after'], $this->nodesRun($execution), 'finished steps are not run again');
        $this->assertSame(1, $this->calls['https://npm.example.com/api/tokens']);

        [$failed, $again] = $execution->steps()->where('node_id', 'backup')->orderBy('id')->get()->all();
        $this->assertSame(StepStatus::Failed, $failed->status);
        $this->assertSame(StepStatus::Complete, $again->status);
        $this->assertSame($failed->id, $again->retry_of_id);
        $this->assertSame(1, $again->attempt, 'a re-run starts a fresh count of attempts');

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/api/backup') && $request->header('Authorization') === ['Bearer '.self::JWT]);
        $this->assertNull($execution->real_values_until);
        $this->assertSame(0, ExecutionMaskedValue::query()->where('execution_id', $execution->id)->count(), 'a completed run holds masks only');
    }

    public function test_the_real_values_are_removed_after_the_window_and_the_run_can_no_longer_be_rerun(): void
    {
        $execution = $this->runWorkflow($this->backupWorkflow());

        $this->travel(23)->hours();
        $this->sweep();
        $this->assertSame(1, ExecutionMaskedValue::query()->where('execution_id', $execution->id)->count());

        $this->travel(2)->hours();
        $this->sweep();
        $this->assertSame(0, ExecutionMaskedValue::query()->where('execution_id', $execution->id)->count());
        $this->assertSame(__('engine.rerun.real_values_gone'), $this->engine()->rerunProblem($execution->refresh()));

        $this->expectException(InvalidArgumentException::class);
        $this->engine()->rerun($execution);
    }

    public function test_with_the_window_off_a_run_that_masked_something_drops_it_at_once(): void
    {
        config(['workflows.rerun.keep_real_values_hours' => 0]);

        $execution = $this->runWorkflow($this->backupWorkflow());

        $this->assertSame(0, ExecutionMaskedValue::query()->where('execution_id', $execution->id)->count());
        $this->assertSame(__('engine.rerun.real_values_gone'), $this->engine()->rerunProblem($execution));
    }

    public function test_a_run_that_masked_nothing_can_be_rerun_long_after_it_failed(): void
    {
        $execution = $this->runWorkflow($this->backupWorkflow(withLogin: false));
        $this->assertNull($execution->real_values_until);

        $this->travel(30)->days();
        $this->engine()->rerun($execution);

        $this->assertSame(ExecutionStatus::Complete, $execution->refresh()->status);
    }

    public function test_a_parallel_branch_the_failure_cancelled_starts_over(): void
    {
        $workflow = $this->publishedWorkflow($this->graph(
            [
                'start' => 'start',
                'fork' => 'fork',
                'backup' => ['core.http_request', ['url' => 'https://npm.example.com/api/backup'], ['max_retries' => 0]],
                'pause' => 'pause',
            ],
            ['start->fork', 'fork:a->backup', 'fork:b->pause'],
        ));

        $execution = $this->runWorkflow($workflow);
        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertSame(StepStatus::Cancelled, $execution->steps()->where('node_id', 'pause')->sole()->status);

        $this->engine()->rerun($execution);

        $execution->refresh();
        $this->assertSame(ExecutionStatus::Waiting, $execution->status, 'the run now waits on the branch that never got to run');
        $this->assertSame([StepStatus::Cancelled, StepStatus::Waiting], $execution->steps()->where('node_id', 'pause')->orderBy('id')->get()->map->status->all());
        $this->assertSame(StepStatus::Complete, $execution->steps()->where('node_id', 'backup')->latest('id')->first()->status);
    }

    public function test_a_loop_carries_on_from_the_item_whose_step_failed(): void
    {
        $workflow = $this->publishedWorkflow($this->graph(
            [
                'start' => 'start',
                'each' => ['each', ['items' => ['one', 'two', 'three']]],
                'backup' => ['core.http_request', ['url' => 'https://npm.example.com/api/backup'], ['max_retries' => 0]],
                'done' => 'emit',
            ],
            ['start->each', 'each:item->backup', 'each:done->done'],
        ));

        $execution = $this->runWorkflow($workflow);
        $this->assertSame(ExecutionStatus::Failed, $execution->status);

        $this->engine()->rerun($execution);

        $execution->refresh();
        $this->assertSame(ExecutionStatus::Complete, $execution->status);
        $this->assertSame(['count' => 3], $this->stepFor($execution, 'each')->output);
        $this->assertSame(3, $execution->steps()->where('node_id', 'backup')->where('status', StepStatus::Complete)->count());
        $this->assertSame(4, $this->calls['https://npm.example.com/api/backup'], 'only the failed item is asked again');
    }

    public function test_a_run_that_did_not_fail_at_a_step_cannot_be_rerun(): void
    {
        $complete = $this->runWorkflow($this->publishedWorkflow($this->graph(['start' => 'start', 'next' => 'emit'], ['start->next'])));
        $terminated = $this->runWorkflow($this->publishedWorkflow($this->graph(['start' => 'start', 'stop' => ['stop', ['status' => 'failed']]], ['start->stop'])));

        $this->assertSame(__('engine.rerun.only_failed_runs'), $this->engine()->rerunProblem($complete));
        $this->assertSame(ExecutionStatus::Failed, $terminated->status);
        $this->assertSame(__('engine.rerun.did_not_fail_at_a_step'), $this->engine()->rerunProblem($terminated));
    }

    public function test_a_run_another_run_started_and_waited_on_is_rerun_from_that_run(): void
    {
        $child = $this->backupWorkflow();
        $parent = $this->publishedWorkflow($this->graph(
            ['start' => 'start', 'call' => ['call', ['workflow_id' => $child->id]]],
            ['start->call'],
        ), $child->workspace);

        $parentRun = $this->runWorkflow($parent);
        $childRun = Execution::query()->where('workflow_id', $child->id)->sole();

        $this->assertSame(ExecutionStatus::Failed, $childRun->status);
        $this->assertSame(0, ExecutionMaskedValue::query()->where('execution_id', $childRun->id)->count(), 'nothing is kept for a run that cannot be re-run');
        $this->assertSame(__('engine.rerun.started_by_another_run'), $this->engine()->rerunProblem($childRun));

        $this->engine()->rerun($parentRun);

        $this->assertSame(ExecutionStatus::Complete, $parentRun->refresh()->status);
        $this->assertSame(2, Execution::query()->where('workflow_id', $child->id)->count(), 'the parent starts the child again');
    }

    public function test_an_editor_reruns_from_the_run_page_and_it_is_audited(): void
    {
        $workspace = Workspace::factory()->create();
        $editor = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();
        $execution = $this->runWorkflow($this->backupWorkflow(workspace: $workspace));

        $page = route('workspaces.executions.show', [$workspace, $execution]);

        $this->actingAs($editor)->get($page)->assertInertia(fn (Assert $page) => $page
            ->where('offersRerun', true)
            ->where('rerunProblem', null)
            ->whereNot('run.realValuesUntil', null));

        $this->actingAs($editor)->from($page)->post(route('workspaces.executions.rerun', [$workspace, $execution]))
            ->assertRedirect($page)
            ->assertInertiaFlash('toast.variant', 'success');

        $this->actingAs($editor)->get($page)->assertInertia(fn (Assert $page) => $page->where('offersRerun', false));

        $this->assertSame(ExecutionStatus::Complete, $execution->refresh()->status);
        $this->assertSame(['run.rerun'], AuditLog::query()->where('user_id', $editor->id)->pluck('action')->all());
    }

    public function test_the_run_page_says_why_a_failed_run_cannot_be_rerun(): void
    {
        $workspace = Workspace::factory()->create();
        $editor = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();
        $execution = $this->runWorkflow($this->backupWorkflow(workspace: $workspace));
        $this->travel(2)->days();
        $this->sweep();

        $this->actingAs($editor)->get(route('workspaces.executions.show', [$workspace, $execution]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('offersRerun', true)
                ->where('rerunProblem', __('engine.rerun.real_values_gone')));
    }

    public function test_a_viewer_is_not_offered_a_rerun_and_cannot_start_one(): void
    {
        $workspace = Workspace::factory()->create();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        $execution = $this->runWorkflow($this->backupWorkflow(workspace: $workspace));

        $this->actingAs($viewer)->get(route('workspaces.executions.show', [$workspace, $execution]))
            ->assertInertia(fn (Assert $page) => $page->where('offersRerun', false));
        $this->actingAs($viewer)->post(route('workspaces.executions.rerun', [$workspace, $execution]))->assertForbidden();

        $this->assertSame(ExecutionStatus::Failed, $execution->refresh()->status);
    }
}
