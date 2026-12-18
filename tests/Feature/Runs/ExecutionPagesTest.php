<?php

namespace Tests\Feature\Runs;

use App\Engine\Editor\CanvasMapper;
use App\Engine\Editor\RunCanvas;
use App\Engine\Redactor;
use App\Enums\ExecutionStatus;
use App\Enums\StepStatus;
use App\Enums\WorkspaceRole;
use App\Models\Execution;
use App\Models\ExecutionStep;
use App\Models\Secret;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class ExecutionPagesTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerFixtureNodes();
    }

    private function branchingWorkflow(Workspace $workspace): Workflow
    {
        return $this->publishedWorkflow($this->graph(
            ['start' => 'start', 'check' => ['route', ['take' => 'true']], 'yes' => 'emit', 'no' => 'emit'],
            ['start->check', 'check:true->yes', 'check:false->no'],
        ), $workspace);
    }

    /**
     * The run page's props, as a person sees it, with a step selected.
     *
     * @return array<string, mixed>
     */
    private function runPage(User $user, Execution $execution, ?ExecutionStep $step = null): array
    {
        $response = $this->actingAs($user)->get(route('workspaces.executions.show', [$execution->workspace, $execution, 'step' => $step?->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('executions/show'));

        return $response->viewData('page')['props'];
    }

    /**
     * The runs list's props.
     *
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    private function runsList(User $user, Workspace $workspace, array $query = []): array
    {
        $response = $this->actingAs($user)->get(route('workspaces.executions', [$workspace, ...$query]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('executions/index'));

        return $response->viewData('page')['props'];
    }

    public function test_the_run_list_shows_only_this_workspaces_runs_and_filters_by_workflow(): void
    {
        $workspace = Workspace::factory()->create();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        $first = $this->runWorkflow($this->branchingWorkflow($workspace));
        $second = $this->runWorkflow($this->branchingWorkflow($workspace));
        $foreign = $this->runWorkflow($this->branchingWorkflow(Workspace::factory()->create()));

        $references = fn (array $props) => array_column($props['executions']['data'], 'reference');
        $listed = $references($this->runsList($viewer, $workspace));

        $this->assertContains(Execution::reference($first->id), $listed);
        $this->assertContains(Execution::reference($second->id), $listed);
        $this->assertNotContains(Execution::reference($foreign->id), $listed);

        $filtered = $this->runsList($viewer, $workspace, ['workflow' => $first->workflow_id]);
        $this->assertSame([Execution::reference($first->id)], $references($filtered));
        $this->assertSame($first->workflow_id, $filtered['filters']['workflow']);
    }

    public function test_the_run_list_searches_references_and_run_data_and_filters_by_day(): void
    {
        $workspace = Workspace::factory()->create();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        $order = $this->runWorkflow($this->branchingWorkflow($workspace));
        $order->forceFill(['input' => ['customer' => 'Zoë Ackerman'], 'created_at' => now()->subDays(3)])->save();
        $failed = $this->runWorkflow($this->branchingWorkflow($workspace));
        $failed->forceFill(['error' => ['message' => 'Timed out after 30s (100% of budget)']])->save();
        $plain = $this->runWorkflow($this->branchingWorkflow($workspace));

        $found = fn (array $query) => array_column($this->runsList($viewer, $workspace, $query)['executions']['data'], 'reference');
        $reference = fn (Execution $run) => Execution::reference($run->id);

        $this->assertSame([$reference($order)], $found(['q' => 'zoë ACKERMAN']));
        $this->assertSame([$reference($order)], $found(['q' => 'ZOË']));
        $this->assertSame([$reference($failed)], $found(['q' => 'timed out']));
        $this->assertSame([$reference($failed)], $found(['q' => '100%']));
        $this->assertSame([], $found(['q' => '_%']));
        $this->assertSame([$reference($plain)], $found(['q' => '#'.$reference($plain)]));
        $this->assertSame([$reference($plain)], $found(['q' => $plain->id]));

        $this->assertSame([$reference($order)], $found(['to' => now()->subDays(2)->toDateString()]));
        $this->assertEqualsCanonicalizing([$reference($failed), $reference($plain)], $found(['from' => now()->toDateString()]));
        $this->assertCount(3, $found(['from' => 'not-a-date']));
        $this->assertSame('', $this->runsList($viewer, $workspace, ['from' => 'not-a-date'])['filters']['from']);
    }

    public function test_a_run_shows_its_steps_and_the_nodes_it_never_reached(): void
    {
        $workspace = Workspace::factory()->create();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        $execution = $this->runWorkflow($this->branchingWorkflow($workspace));

        $page = $this->runPage($viewer, $execution);

        $this->assertSame('Complete', $page['run']['statusLabel']);
        $this->assertFalse($page['canCancel']);
        $this->assertSame('no', $page['notRun']['names']);
        $this->assertNull($page['selected']);

        $statuses = array_map(fn (array $status) => $status['status'], $page['statuses']);
        $this->assertSame(['start' => 'complete', 'check' => 'complete', 'yes' => 'complete', 'no' => 'not_run'], $statuses);

        $yes = $this->stepFor($execution, 'yes');
        $this->assertSame($yes->id, collect($page['steps'])->where('nodeId', 'yes')->last()['id']);

        $selected = $this->runPage($viewer, $execution, $yes)['selected'];
        $this->assertSame($yes->id, $selected['id']);
        $this->assertNotNull($selected['output']);
    }

    public function test_a_node_inside_a_loop_can_be_viewed_one_iteration_at_a_time(): void
    {
        $workspace = Workspace::factory()->create();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        $execution = $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => ['core.webhook_trigger', ['method' => 'POST', 'verification' => 'none']], 'each' => ['core.for_loop', ['items' => '{{ trigger.body.names }}']], 'greet' => ['core.compose', ['template' => 'Hi {{ item }}']]],
            ['start->each', 'each:item->greet'],
        ), $workspace), ['body' => ['names' => ['Ada', 'Grace', 'Linus']]]);
        $greetings = $execution->steps()->where('node_id', 'greet')->orderBy('id')->get();

        $this->assertSame($greetings[2]->id, collect($this->runPage($viewer, $execution)['steps'])->where('nodeId', 'greet')->last()['id']);

        $last = $this->runPage($viewer, $execution, $greetings[2])['selected'];
        $this->assertSame([$greetings[0]->id, $greetings[1]->id, $greetings[2]->id], array_column($last['iterations'], 'stepId'));
        $this->assertSame('Iteration 3 of 3 · Complete', collect($last['iterations'])->firstWhere('current', true)['label']);
        $this->assertStringContainsString('Hi Linus', $last['output']['json']);

        $first = $this->runPage($viewer, $execution, $greetings[0])['selected'];
        $this->assertStringContainsString('Hi Ada', $first['output']['json']);
        $this->assertStringNotContainsString('Hi Linus', $first['output']['json']);
        $this->assertStringContainsString('Hi Grace', $this->runPage($viewer, $execution, $greetings[1])['selected']['output']['json']);

        $this->assertSame([], $this->runPage($viewer, $execution, $this->stepFor($execution, 'start'))['selected']['iterations']);
    }

    public function test_a_finished_loop_shows_its_results_as_placeholders_read_them(): void
    {
        $workspace = Workspace::factory()->create();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        $execution = $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => ['core.webhook_trigger', ['method' => 'POST', 'verification' => 'none']], 'each' => ['core.for_loop', ['items' => '{{ trigger.body.names }}']], 'greet' => ['core.compose', ['template' => 'Hi {{ item }}']]],
            ['start->each', 'each:item->greet'],
        ), $workspace), ['body' => ['names' => ['Ada', 'Grace']]]);

        $output = $this->runPage($viewer, $execution, $this->stepFor($execution, 'each'))['selected']['output']['json'];

        $this->assertStringContainsString('"results"', $output);
        $this->assertStringContainsString('Hi Grace', $output);
        $this->assertStringContainsString('"count": 2', $output);
    }

    public function test_a_while_loops_iterations_are_not_counted_and_its_type_follows_its_settings(): void
    {
        $workspace = Workspace::factory()->create();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        $execution = $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'each' => ['core.for_loop', ['items' => '{{ [1, 2] }}']],
                'poll' => ['core.while_loop', ['condition' => '{{ loop.index < 1 }}', 'check_after' => true]], 'tick' => ['core.compose', ['template' => 'tick {{ loop.index }}']]],
            ['start->each', 'each:item->poll', 'poll:iteration->tick'],
        ), $workspace));
        $last = $execution->steps()->where('node_id', 'tick')->orderBy('id')->get()->last();

        $this->assertSame('Iteration 2 › 2', RunCanvas::scopeLabel($last->scope_key));
        $this->assertSame('Iteration 2', RunCanvas::iterationLabel($last));

        $page = $this->runPage($viewer, $execution);
        $this->assertStringContainsString('Do while loop', collect($page['steps'])->firstWhere('nodeId', 'poll')['details']);

        $labels = array_column($this->runPage($viewer, $execution, $last)['selected']['iterations'], 'label');
        $this->assertContains('Iteration 2 › 2 · Complete', $labels);
        $this->assertEmpty(array_filter($labels, fn (string $label) => str_contains($label, 'Iteration 2 › 2 of')));

        $poll = $execution->steps()->where('node_id', 'poll')->orderBy('id')->get()->last();
        $output = $this->runPage($viewer, $execution, $poll)['selected']['output']['json'];
        $this->assertStringContainsString('"count": 2', $output);
        $this->assertStringContainsString('"last"', $output);
        $this->assertStringContainsString('tick 1', $output);
    }

    public function test_a_steps_input_can_be_read_as_written_where_placeholders_were_filled_in(): void
    {
        $workspace = Workspace::factory()->create();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        $execution = $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'poll' => ['core.while_loop', ['condition' => '{{ loop.index < 1 }}', 'check_after' => true]], 'tick' => ['core.compose', ['template' => 'plain text']]],
            ['start->poll', 'poll:iteration->tick'],
        ), $workspace));

        $this->assertFalse($this->stepFor($execution, 'poll')->input['condition']);

        $poll = $execution->steps()->where('node_id', 'poll')->orderBy('id')->get()->last();
        $input = $this->runPage($viewer, $execution, $poll)['selected']['input'];
        $this->assertStringContainsString('"condition": false', $input['json']);
        $this->assertStringContainsString('"condition": "{{ loop.index < 1 }}"', $input['settings']);

        $tick = $this->runPage($viewer, $execution, $execution->steps()->where('node_id', 'tick')->orderBy('id')->get()->last())['selected']['input'];
        $this->assertNotNull($tick['json']);
        $this->assertNull($tick['settings'], 'with nothing filled in, there is no input as written to switch to');
    }

    public function test_a_steps_input_as_written_masks_secrets_typed_into_its_settings(): void
    {
        $workspace = Workspace::factory()->create();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        Secret::factory()->for($workspace)->create(['value' => 'sk_live_supersecret']);
        $execution = $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'leak' => ['core.compose', ['template' => 'key sk_live_supersecret {{ 1 + 1 }}']]],
            ['start->leak'],
        ), $workspace));

        $this->actingAs($viewer)->get(route('workspaces.executions.show', [$workspace, $execution, 'step' => $this->stepFor($execution, 'leak')->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('selected.input.settings', fn (string $settings) => str_contains($settings, 'key ******** {{ 1 + 1 }}'))
                ->where('selected.input.json', fn (string $json) => str_contains($json, 'key ******** 2')))
            ->assertDontSee('sk_live_supersecret');
    }

    public function test_a_steps_input_as_written_leaves_what_the_run_let_through_unmasked(): void
    {
        $workspace = Workspace::factory()->create();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        $graph = $this->graph(
            ['start' => 'core.manual_trigger', 'next' => ['core.compose', ['template' => '{{ 1 + 1 }} https://x.test/?access_token=cursor-2222']]],
            ['start->next'],
        );
        $graph['nodes'][0]['masking'] = ['never' => ['values.cursor_token']];
        $execution = $this->runWorkflow($this->publishedWorkflow($graph, $workspace), ['values' => ['cursor_token' => 'cursor-2222']]);

        $this->assertSame(['cursor-2222'], $execution->let_through);

        $settings = $this->runPage($viewer, $execution, $this->stepFor($execution, 'next'))['selected']['input']['settings'];
        $this->assertStringContainsString('{{ 1 + 1 }} https://x.test/?access_token=cursor-2222', $settings);
        $this->assertStringNotContainsString('access_token='.Redactor::MASK, $settings);
    }

    public function test_each_attempt_of_a_retried_step_can_be_opened(): void
    {
        $workspace = Workspace::factory()->create();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        $execution = $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'start', 'call' => ['flaky', ['fail_times' => 1], ['max_retries' => 2, 'backoff_seconds' => 0]]],
            ['start->call'],
        ), $workspace));
        [$first, $second] = $execution->steps()->where('node_id', 'call')->orderBy('id')->get();

        $this->assertSame($second->id, collect($this->runPage($viewer, $execution)['steps'])->where('nodeId', 'call')->last()['id']);

        $latest = $this->runPage($viewer, $execution, $second)['selected'];
        $this->assertSame([['id' => $first->id, 'attempt' => 1], ['id' => $second->id, 'attempt' => 2]], $latest['attempts']);
        $this->assertSame([], $latest['iterations']);

        $earlier = $this->runPage($viewer, $execution, $first)['selected'];
        $this->assertSame('Failed', $earlier['statusLabel']);
        $this->assertStringContainsString('Attempt 1', $earlier['details']);
    }

    public function test_guests_cannot_open_runs_and_runs_of_other_workspaces_are_treated_as_removed(): void
    {
        $workspace = Workspace::factory()->create();
        $execution = $this->runWorkflow($this->branchingWorkflow($workspace));
        $guest = User::factory()->memberOf($workspace, WorkspaceRole::Guest)->create();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        $foreign = $this->runWorkflow($this->branchingWorkflow(Workspace::factory()->create()));

        $this->actingAs($guest)->get(route('workspaces.executions', $workspace))->assertForbidden();
        $this->actingAs($guest)->get(route('workspaces.executions.show', [$workspace, $execution]))->assertForbidden();
        $this->actingAs($viewer)->get(route('workspaces.executions.show', [$workspace, $foreign]))->assertRedirect(route('workspaces.executions', $workspace));
        $this->actingAs($viewer)->get(route('workspaces.executions.show', [$workspace, $execution]))->assertOk();
    }

    public function test_editors_can_cancel_a_run_in_progress_and_viewers_cannot(): void
    {
        $workspace = Workspace::factory()->create();
        $editor = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        $execution = $this->runWorkflow($this->publishedWorkflow($this->graph(['start' => 'start', 'nap' => 'pause'], ['start->nap']), $workspace));
        $this->assertSame(ExecutionStatus::Waiting, $execution->status);
        $cancel = route('workspaces.executions.cancel', [$workspace, $execution]);

        $this->assertFalse($this->runPage($viewer, $execution)['canCancel']);
        $this->actingAs($viewer)->post($cancel)->assertForbidden();
        $this->assertSame(ExecutionStatus::Waiting, $execution->refresh()->status);

        $this->assertTrue($this->runPage($editor, $execution)['canCancel']);
        $this->actingAs($editor)->from(route('workspaces.executions.show', [$workspace, $execution]))->post($cancel)
            ->assertRedirect(route('workspaces.executions.show', [$workspace, $execution]))
            ->assertInertiaFlash('toast.text', __('runs.show.run_cancelled'));

        $page = $this->runPage($editor, $execution);
        $this->assertSame('Cancelled by '.$editor->name, $page['run']['cancelledBy']);
        $this->assertFalse($page['canCancel']);

        $execution->refresh();
        $this->assertSame(ExecutionStatus::Cancelled, $execution->status);
        $this->assertSame($editor->id, $execution->cancelled_by);
        $this->assertSame(StepStatus::Cancelled, $this->stepFor($execution, 'nap')->status);
    }

    public function test_editors_can_cancel_a_queued_run_from_the_runs_list_and_viewers_cannot(): void
    {
        $workspace = Workspace::factory()->create();
        $editor = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        $workflow = $this->branchingWorkflow($workspace);
        $workflow->update(['max_runs_per_minute' => 1]);
        $finished = $this->runWorkflow($workflow);
        $queued = $this->runWorkflow($workflow);

        $rows = fn (User $user) => collect($this->runsList($user, $workspace)['executions']['data'])->keyBy('id');

        $seenByViewer = $rows($viewer);
        $this->assertSame('Queued', $seenByViewer[$queued->id]['status']['label']);
        $this->assertNull($seenByViewer[$queued->id]['cancelUrl']);
        $this->actingAs($viewer)->post(route('workspaces.executions.cancel', [$workspace, $queued]))->assertForbidden();

        $seenByEditor = $rows($editor);
        $this->assertTrue($seenByEditor[$queued->id]['isUnfinished']);
        $this->assertSame(route('workspaces.executions.cancel', [$workspace, $queued]), $seenByEditor[$queued->id]['cancelUrl']);
        $this->assertFalse($seenByEditor[$finished->id]['isUnfinished'], 'a finished run offers no cancel');

        $this->actingAs($editor)->from(route('workspaces.executions', $workspace))->post($seenByEditor[$queued->id]['cancelUrl'])
            ->assertRedirect(route('workspaces.executions', $workspace));

        $queued->refresh();
        $this->assertSame(ExecutionStatus::Cancelled, $queued->status);
        $this->assertSame($editor->id, $queued->cancelled_by);
    }

    public function test_a_run_from_another_workspace_cannot_be_cancelled_from_the_runs_list(): void
    {
        $workspace = Workspace::factory()->create();
        $editor = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();
        $foreign = $this->runWorkflow($this->publishedWorkflow($this->graph(['start' => 'start', 'nap' => 'pause'], ['start->nap'])));

        $this->actingAs($editor)->post(route('workspaces.executions.cancel', [$workspace, $foreign]))->assertNotFound();

        $this->assertSame(ExecutionStatus::Waiting, $foreign->refresh()->status);
    }

    public function test_a_dot_travels_along_the_connection_into_an_active_step_until_it_finishes(): void
    {
        $workspace = Workspace::factory()->create();
        $editor = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();
        $execution = $this->runWorkflow($this->publishedWorkflow($this->graph(['start' => 'start', 'nap' => 'pause', 'after' => 'emit'], ['start->nap', 'nap->after']), $workspace));
        $this->assertSame(StepStatus::Waiting, $this->stepFor($execution, 'nap')->status);

        $this->assertSame(['e0'], $this->runPage($editor, $execution)['activeEdges']);

        $this->stepFor($execution, 'nap')->update(['status' => StepStatus::Complete]);
        $execution->update(['status' => ExecutionStatus::Complete]);

        $this->assertSame([], $this->runPage($editor, $execution)['activeEdges']);
    }

    public function test_the_run_canvas_can_be_moved_around_but_its_nodes_cannot_be_dragged(): void
    {
        $workspace = Workspace::factory()->create();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        $execution = $this->runWorkflow($this->branchingWorkflow($workspace));

        foreach ($this->runPage($viewer, $execution)['canvas']['nodes'] as $node) {
            $this->assertFalse($node['draggable']);
        }
    }

    public function test_the_run_page_and_the_editor_draw_connections_the_same_way(): void
    {
        $workspace = Workspace::factory()->create();
        $editor = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();
        $workflow = $this->branchingWorkflow($workspace);
        $execution = $this->runWorkflow($workflow);

        $runEdges = $this->runPage($editor, $execution)['canvas']['edges'];
        $editorEdges = $this->actingAs($editor)->get(route('workspaces.workflows.edit', [$workspace, $workflow]))->assertOk()->inertiaProps('canvas.edges');

        $this->assertSame([CanvasMapper::EDGE_TYPE], array_values(array_unique([...array_column($runEdges, 'type'), ...array_column($editorEdges, 'type')])));
    }

    public function test_the_run_page_lists_the_runs_variables_with_their_current_values(): void
    {
        $workspace = Workspace::factory()->create();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        $workflow = $this->publishedWorkflow([
            ...$this->graph(
                ['start' => 'start', 'add' => ['core.variable_update', ['variable' => 'attempts', 'operation' => 'increment', 'amount' => 2]], 'wait' => 'pause'],
                ['start->add', 'add->wait'],
            ),
            'variables' => [
                ['name' => 'attempts', 'type' => 'number', 'value' => '1'],
                ['name' => 'tags', 'type' => 'array', 'value' => '["new"]'],
                ['name' => 'due', 'type' => 'datetime', 'value' => ''],
            ],
        ], $workspace);
        $execution = $this->runWorkflow($workflow);

        $variables = $this->runPage($viewer, $execution)['variables'];
        $this->assertSame(['attempts', 'tags', 'due'], array_column($variables, 'name'));
        $this->assertSame(['Number', 'Array', 'Date & time'], array_column($variables, 'type'));
        $this->assertSame('3', $variables[0]['value']);
        $this->assertStringContainsString('new', $variables[1]['value']);
        $this->assertSame('', $variables[2]['value'], 'the page shows an empty value as (empty)');

        $execution->variables()->where('name', 'attempts')->update(['value' => '7']);
        $this->assertSame('7', $this->runPage($viewer, $execution)['variables'][0]['value']);

        $plain = $this->runWorkflow($this->branchingWorkflow($workspace));
        $this->assertSame([], $this->runPage($viewer, $plain)['variables']);
    }
}
