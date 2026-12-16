<?php

namespace Tests\Feature\Editor;

use App\Engine\Editor\CanvasMapper;
use App\Engine\Editor\RunCanvas;
use App\Engine\Graph\GraphValidator;
use App\Engine\Graph\WorkflowGraph;
use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTrigger;
use App\Models\Workspace;
use App\Services\Workflows;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\EditsWorkflows;
use Tests\Concerns\RunsWorkflows;
use Tests\Fixtures\Packages\Acme\AcmeServiceProvider;
use Tests\TestCase;

class WorkflowEditorTest extends TestCase
{
    use EditsWorkflows, RefreshDatabase, RunsWorkflows;

    /**
     * @param  array<string, mixed>|null  $graph
     * @return array{Workspace, Workflow, User}
     */
    private function setUpEditor(?array $graph = null, WorkspaceRole $role = WorkspaceRole::Editor): array
    {
        $workspace = Workspace::factory()->create();
        $user = User::factory()->memberOf($workspace, $role)->create();
        $workflow = Workflow::factory()->for($workspace)->create(['draft_graph' => $graph ?? $this->graph(
            ['start' => 'core.manual_trigger', 'fetch' => ['core.http_request', ['url' => 'https://api.example.com']], 'check' => ['core.conditional', ['condition' => '{{ true }}']]],
            ['start->fetch', 'fetch->check'],
        )]);

        return [$workspace, $workflow, $user];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function act(string $method, string $action, Workflow $workflow, array $data = [], array $parameters = []): TestResponse
    {
        return $this->{$method}($this->editorRoute($action, $workflow, $parameters), $data);
    }

    /**
     * A node as the canvas draws it.
     *
     * @return array<string, mixed>
     */
    private function canvasNode(Workflow $workflow, string $id): array
    {
        return collect($this->editorProps($workflow, 'canvas.nodes'))->firstWhere('id', $id);
    }

    /**
     * One of the selected node's fields, as the settings panel shows it.
     *
     * @return array<string, mixed>|null
     */
    private function inspectorField(Workflow $workflow, string $name): ?array
    {
        return collect($this->editorProps($workflow, 'inspector.fields'))->firstWhere('name', $name);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function saveSettings(Workflow $workflow, array $changes): TestResponse
    {
        return $this->put($this->editorRoute('settings', $workflow), [...$this->editorProps($workflow, 'settings.values'), ...$changes]);
    }

    public function test_viewers_see_the_editor_read_only_and_guests_are_refused(): void
    {
        [$workspace, $workflow] = $this->setUpEditor();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        $guest = User::factory()->memberOf($workspace, WorkspaceRole::Guest)->create();

        $this->openEditor($viewer, $workflow)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('workflows/edit')
                ->where('can.edit', false)
                ->where('can.publish', false)
                ->where('palette', [])
                ->has('canvas.nodes', 3));

        $this->actingAs($guest)->get(route('workspaces.workflows.edit', [$workspace, $workflow]))->assertForbidden();
    }

    public function test_a_workflow_from_another_workspace_is_not_found(): void
    {
        [$workspace, , $user] = $this->setUpEditor();
        $foreign = Workflow::factory()->create();

        $this->actingAs($user)->get(route('workspaces.workflows.edit', [$workspace, $foreign]))->assertNotFound();
    }

    public function test_viewers_cannot_change_the_draft(): void
    {
        [$workspace, $workflow] = $this->setUpEditor();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        $this->openEditor($viewer, $workflow);

        $this->act('post', 'add', $workflow, ['type' => 'core.compose'])->assertForbidden();
        $this->act('post', 'connect', $workflow, ['source' => 'check', 'sourceHandle' => 'true', 'target' => 'start'])->assertForbidden();
        $this->act('post', 'remove', $workflow, ['nodes' => ['fetch']])->assertRedirect($this->editorUrl($workflow));

        $this->assertCount(3, $workflow->refresh()->draft()->nodes);
    }

    public function test_adding_a_node_saves_it_with_defaults_after_the_selected_node(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor();
        $this->openEditor($user, $workflow, 'check');

        $this->act('post', 'add', $workflow, ['type' => 'core.compose', 'after' => 'check'])
            ->assertRedirect($this->editorUrl($workflow, 'compose'))
            ->assertInertiaFlash('added.id', 'compose');
        $this->assertSame('compose', $this->selectedNode($workflow));

        $this->selectNode($workflow, 'check');
        $this->act('post', 'add', $workflow, ['type' => 'core.compose', 'after' => 'check']);

        $graph = $workflow->refresh()->draft();
        $this->assertSame(['parse_json' => false], $graph->node('compose')->config);
        $this->assertTrue($graph->hasEdge('check', 'true', 'compose'));
        $this->assertTrue($graph->hasEdge('check', 'false', 'compose_2'), 'the second node takes the next free output');
    }

    public function test_a_node_dropped_on_the_canvas_lands_where_it_was_dropped_without_connecting(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor();
        $this->openEditor($user, $workflow, 'check');

        $this->act('post', 'add', $workflow, ['type' => 'core.compose', 'position' => ['x' => 610.4, 'y' => 330], 'after' => 'check'])
            ->assertRedirect($this->editorUrl($workflow, 'compose'));
        $this->assertSame('compose', $this->selectedNode($workflow));

        $graph = $workflow->refresh()->draft();
        $this->assertSame(['x' => 500.0, 'y' => 300.0], $graph->node('compose')->position);
        $this->assertSame([], $graph->incoming('compose'));
    }

    public function test_undo_and_redo_step_through_draft_changes_and_a_new_change_clears_redo(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor();
        $this->openEditor($user, $workflow)->assertInertia(fn (Assert $page) => $page->where('history.canUndo', false));

        $this->act('post', 'add', $workflow, ['type' => 'core.compose']);
        $this->act('patch', 'move', $workflow, ['positions' => [['id' => 'compose', 'x' => 900, 'y' => 40]]]);

        $this->act('post', 'undo', $workflow);
        $this->assertTrue($this->editorProps($workflow, 'history.canRedo'));
        $this->assertSame(['x' => 300.0, 'y' => 160.0], $workflow->refresh()->draft()->node('compose')->position);

        $this->act('post', 'undo', $workflow);
        $this->assertFalse($this->editorProps($workflow, 'history.canUndo'));
        $this->assertNull($this->selectedNode($workflow));
        $this->assertFalse($workflow->refresh()->draft()->has('compose'));

        $this->act('post', 'redo', $workflow);
        $this->assertTrue($workflow->refresh()->draft()->has('compose'));

        $this->act('patch', 'move', $workflow, ['positions' => [['id' => 'fetch', 'x' => 5, 'y' => 5]]]);
        $this->assertFalse($this->editorProps($workflow, 'history.canRedo'));
    }

    public function test_copied_nodes_paste_with_new_ids_their_connections_and_an_offset(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor();
        $this->openEditor($user, $workflow);
        $original = $workflow->draft();

        $this->act('post', 'copy', $workflow, ['nodes' => ['fetch', 'check', 'missing']])->assertInertiaFlash('toast.text', 'Copied 2 nodes.');
        $this->assertTrue($this->editorProps($workflow, 'history.hasClipboard'));
        $this->act('post', 'paste', $workflow)->assertInertiaFlash('selectNodes', ['fetch_2', 'check_2']);

        $graph = $workflow->refresh()->draft();
        $this->assertSame($graph->node('fetch')->config, $graph->node('fetch_2')->config);
        $this->assertSame(['x' => $original->node('check')->position['x'] + 40, 'y' => $original->node('check')->position['y'] + 40], $graph->node('check_2')->position);
        $this->assertTrue($graph->hasEdge('fetch_2', 'main', 'check_2'));
        $this->assertSame([], $graph->incoming('fetch_2'), 'connections to nodes outside the copy are left out');

        $this->act('post', 'paste', $workflow, ['at' => ['x' => 1000, 'y' => 500]]);

        $graph = $workflow->refresh()->draft();
        $this->assertSame(['x' => 1000.0, 'y' => 500.0], $graph->node('fetch_3')->position, 'the copy starts at the position given');
    }

    public function test_cut_removes_the_nodes_and_keeps_them_for_pasting(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor();
        $this->openEditor($user, $workflow, 'check');

        $this->act('post', 'cut', $workflow, ['nodes' => ['check']]);
        $this->assertNull($this->selectedNode($workflow));
        $this->assertFalse($workflow->refresh()->draft()->has('check'));

        $this->act('post', 'paste', $workflow);
        $this->assertTrue($workflow->refresh()->draft()->has('check'));
    }

    public function test_moving_several_nodes_saves_each_position_as_one_change_to_undo(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor();
        $original = $workflow->draft();
        $this->openEditor($user, $workflow);

        $this->act('patch', 'move', $workflow, ['positions' => [
            ['id' => 'fetch', 'x' => 500.4, 'y' => 40],
            ['id' => 'check', 'x' => 800, 'y' => 40.6],
            ['id' => 'missing', 'x' => 1, 'y' => 1],
        ]]);
        $this->assertTrue($this->editorProps($workflow, 'history.canUndo'));

        $graph = $workflow->refresh()->draft();
        $this->assertSame(['x' => 500.0, 'y' => 40.0], $graph->node('fetch')->position);
        $this->assertSame(['x' => 800.0, 'y' => 41.0], $graph->node('check')->position);

        $this->act('post', 'undo', $workflow);
        $this->assertFalse($this->editorProps($workflow, 'history.canUndo'));

        $graph = $workflow->refresh()->draft();
        $this->assertEquals($original->node('fetch')->position, $graph->node('fetch')->position);
        $this->assertEquals($original->node('check')->position, $graph->node('check')->position);
    }

    public function test_nodes_that_have_not_moved_leave_nothing_to_undo(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor();
        $position = $workflow->draft()->node('fetch')->position;
        $this->openEditor($user, $workflow);

        $this->act('patch', 'move', $workflow, ['positions' => [['id' => 'fetch', 'x' => $position['x'], 'y' => $position['y']]]]);

        $this->assertFalse($this->editorProps($workflow, 'history.canUndo'));
    }

    public function test_duplicate_copies_nodes_and_their_connections_without_touching_the_clipboard(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor();
        $original = $workflow->draft();
        $this->openEditor($user, $workflow);

        $this->act('post', 'duplicate', $workflow, ['nodes' => ['fetch', 'check']])->assertInertiaFlash('selectNodes', ['fetch_2', 'check_2']);
        $this->assertFalse($this->editorProps($workflow, 'history.hasClipboard'));
        $this->assertNull($this->selectedNode($workflow));

        $graph = $workflow->refresh()->draft();
        $this->assertSame($graph->node('fetch')->config, $graph->node('fetch_2')->config);
        $this->assertEquals(['x' => $original->node('check')->position['x'] + 40, 'y' => $original->node('check')->position['y'] + 40], $graph->node('check_2')->position);
        $this->assertTrue($graph->hasEdge('fetch_2', 'main', 'check_2'));
        $this->assertSame([], $graph->incoming('fetch_2'));
    }

    public function test_viewers_cannot_move_or_duplicate_nodes(): void
    {
        [$workspace, $workflow] = $this->setUpEditor();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        $original = $workflow->draft()->toArray();
        $this->openEditor($viewer, $workflow);

        $this->act('patch', 'move', $workflow, ['positions' => [['id' => 'fetch', 'x' => 900, 'y' => 900]]]);
        $this->act('post', 'duplicate', $workflow, ['nodes' => ['fetch']])->assertForbidden();

        $this->assertSame($original, $workflow->refresh()->draft()->toArray());
    }

    public function test_viewers_can_copy_but_cannot_paste_or_undo(): void
    {
        [$workspace, $workflow] = $this->setUpEditor();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        $this->openEditor($viewer, $workflow);

        $this->act('post', 'copy', $workflow, ['nodes' => ['fetch']]);
        $this->assertTrue($this->editorProps($workflow, 'history.hasClipboard'));
        $this->act('post', 'paste', $workflow)->assertForbidden();
        $this->act('post', 'undo', $workflow)->assertForbidden();
        $this->assertFalse($workflow->refresh()->draft()->has('fetch_2'));
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function refusedConnections(): array
    {
        return [
            'cycle' => ['check', 'true', 'fetch', 'That would create a cycle. Use a For loop node to repeat steps.'],
            'duplicate' => ['start', 'main', 'fetch', 'These nodes are already connected.'],
            'into a trigger' => ['fetch', 'main', 'start', 'Triggers start a workflow, so nothing can connect into them.'],
            'error output off' => ['fetch', 'error', 'check', 'Add an "on error" output to HTTP call in its settings to connect its errors.'],
            'unknown port' => ['fetch', 'sideways', 'check', 'HTTP call has no output named "sideways".'],
            'to itself' => ['fetch', 'main', 'fetch', 'A node cannot connect to itself.'],
        ];
    }

    #[DataProvider('refusedConnections')]
    public function test_refuses_connections_with_a_reason(string $source, string $port, string $target, string $reason): void
    {
        $graph = $this->graph(
            ['start' => 'core.manual_trigger', 'fetch' => ['core.http_request', ['url' => 'x']], 'check' => ['core.conditional', ['condition' => '{{ true }}']]],
            ['start->fetch', 'fetch->check'],
        );
        $graph['nodes'][1]['name'] = 'HTTP call';
        [$workspace, $workflow, $user] = $this->setUpEditor($graph);
        $this->openEditor($user, $workflow);

        $this->act('post', 'connect', $workflow, ['source' => $source, 'sourceHandle' => $port, 'target' => $target])
            ->assertRedirect($this->editorUrl($workflow))
            ->assertInertiaFlash('toast', ['text' => $reason, 'variant' => 'danger']);

        $this->assertSame($graph['edges'], $workflow->refresh()->draft_graph['edges']);
    }

    public function test_canvas_events_update_the_saved_draft(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor();
        $this->openEditor($user, $workflow, 'fetch');
        $this->updateNode($workflow, 'fetch', ['errorPath' => true]);

        $this->act('post', 'connect', $workflow, ['source' => 'fetch', 'sourceHandle' => 'error', 'target' => 'check'])->assertInertiaFlashMissing('toast');
        $this->assertTrue($workflow->refresh()->draft()->hasEdge('fetch', 'error', 'check'));

        $this->act('patch', 'move', $workflow, ['positions' => [['id' => 'fetch', 'x' => 412.6, 'y' => 98.2]]]);
        $this->assertSame(['x' => 413.0, 'y' => 98.0], $workflow->refresh()->draft()->node('fetch')->position);

        $this->act('post', 'remove', $workflow, ['edges' => [['source' => 'fetch', 'sourceHandle' => 'error', 'target' => 'check']]]);
        $this->assertFalse($workflow->refresh()->draft()->hasEdge('fetch', 'error', 'check'));

        $this->act('post', 'remove', $workflow, ['nodes' => ['fetch']])->assertRedirect($this->editorUrl($workflow));
        $graph = $workflow->refresh()->draft();
        $this->assertFalse($graph->has('fetch'));
        $this->assertSame([], $graph->edges);
        $this->assertNotNull($workflow->draft_updated_at);
        $this->assertNull($this->selectedNode($workflow), 'removing the selected node closes its settings');
    }

    public function test_node_settings_keep_their_leading_and_trailing_whitespace(): void
    {
        [, $workflow, $user] = $this->setUpEditor($this->graph(['start' => 'core.manual_trigger', 'echo' => 'core.compose'], ['start->echo']));
        $this->openEditor($user, $workflow, 'echo');

        $this->updateNode($workflow, 'echo', ['form' => ['template' => "  Hello {{ trigger.values.name }} \n"]])->assertSessionHasNoErrors();

        $this->assertSame("  Hello {{ trigger.values.name }} \n", $workflow->refresh()->draft()->node('echo')->config['template']);
    }

    public function test_inspector_edits_save_the_node_config(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor();

        $this->openEditor($user, $workflow, 'fetch')->assertInertia(fn (Assert $page) => $page->where('inspector.form.url', 'https://api.example.com'));

        $this->updateNode($workflow, 'fetch', ['nodeName' => 'Fetch order'])->assertSessionHasNoErrors();
        $this->updateNode($workflow, 'fetch', ['form' => ['method' => 'POST']])->assertSessionHasNoErrors();
        $this->updateNode($workflow, 'fetch', ['form' => ['headers' => [['key' => 'X-Order', 'value' => '{{ trigger.values.id }}'], ['key' => '', 'value' => 'ignored']]]])->assertSessionHasNoErrors();
        $this->updateNode($workflow, 'fetch', ['retry' => ['max_retries' => 3]])
            ->assertSessionHasNoErrors()
            ->assertRedirect($this->editorUrl($workflow, 'fetch'));

        $node = $workflow->refresh()->draft()->node('fetch');
        $this->assertSame('Fetch order', $node->name);
        $this->assertSame('POST', $node->config['method']);
        $this->assertSame(['X-Order' => '{{ trigger.values.id }}'], $node->config['headers']);
        $this->assertSame(['max_retries' => 3, 'backoff_seconds' => 30], $node->retry);
    }

    public function test_invalid_node_settings_are_refused_with_errors(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor();
        $this->openEditor($user, $workflow, 'fetch');

        $this->updateNode($workflow, 'fetch', ['nodeName' => ''])->assertSessionHasErrors('nodeName');
        $this->updateNode($workflow, 'fetch', ['nodeName' => 'Fetch', 'retry' => ['max_retries' => 26]])->assertSessionHasErrors('retry.max_retries');

        $this->assertSame('fetch', $workflow->refresh()->draft()->node('fetch')->name);
    }

    public function test_a_while_loop_is_named_after_its_setting_until_it_is_renamed(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor();
        $this->openEditor($user, $workflow, 'fetch');

        $this->act('post', 'add', $workflow, ['type' => 'core.while_loop', 'after' => 'fetch']);
        $this->assertSame('while_loop', $this->selectedNode($workflow));
        $this->reloadEditor($workflow)->assertInertia(fn (Assert $page) => $page
            ->where('inspector.nodeName', 'While loop')
            ->where('inspector.form.max_iterations', fn ($value) => $value == 100));
        $this->assertStringContainsString('Checked before each iteration, so the loop may not run at all if false.', $this->inspectorField($workflow, 'condition')['description']);

        $this->updateNode($workflow, 'while_loop', ['form' => ['check_after' => true]]);
        $this->reloadEditor($workflow)->assertInertia(fn (Assert $page) => $page
            ->where('inspector.nodeName', 'Do while loop')
            ->where('inspector.heading', 'Do while loop'));
        $this->assertStringContainsString('Checked after each iteration, so the loop runs at least once.', $this->inspectorField($workflow, 'condition')['description']);

        $node = $workflow->refresh()->draft()->node('while_loop');
        $this->assertSame('Do while loop', $node->name);
        $this->assertSame('Do while loop', app(CanvasMapper::class)->node($node)['data']['typeLabel']);
        $this->assertSame(['each iteration', 'done'], array_column(app(CanvasMapper::class)->node($node)['data']['ports'], 'label'));

        $this->updateNode($workflow, 'while_loop', ['nodeName' => 'Pages']);
        $this->updateNode($workflow, 'while_loop', ['form' => ['check_after' => false]]);
        $this->assertSame('Pages', $this->editorProps($workflow, 'inspector.nodeName'));

        $node = $workflow->refresh()->draft()->node('while_loop');
        $this->assertSame('Pages', $node->name);
        $this->assertSame('While loop', app(CanvasMapper::class)->node($node)['data']['typeLabel']);
    }

    public function test_the_error_path_is_shown_only_when_turned_on_and_turning_it_off_drops_its_connections(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph(
            ['start' => 'core.manual_trigger', 'fetch' => ['core.http_request', ['url' => 'x']], 'check' => ['core.conditional', ['condition' => '{{ true }}']], 'compose' => 'core.compose'],
            ['start->fetch', 'fetch->check', 'fetch:error->compose'],
        ));
        $this->openEditor($user, $workflow);

        $this->assertTrue($this->canvasNode($workflow, 'fetch')['data']['hasErrorPort'], 'a node with error connections keeps its error output');
        $this->assertFalse($this->canvasNode($workflow, 'check')['data']['hasErrorPort']);

        $this->selectNode($workflow, 'fetch')->assertInertia(fn (Assert $page) => $page->where('inspector.errorPath', true));
        $this->updateNode($workflow, 'fetch', ['errorPath' => false]);

        $graph = $workflow->refresh()->draft();
        $this->assertFalse($graph->node('fetch')->errorPath);
        $this->assertFalse($graph->hasEdge('fetch', 'error', 'compose'));
        $this->assertTrue($graph->hasEdge('fetch', 'main', 'check'));

        $this->updateNode($workflow, 'fetch', ['errorPath' => true]);
        $this->assertTrue($workflow->refresh()->draft()->node('fetch')->errorPath);
    }

    public function test_an_action_can_be_set_to_wait_for_all_its_incoming_branches_and_keeps_the_setting_when_moved(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph(
            ['start' => 'core.manual_trigger', 'fetch' => ['core.http_request', ['url' => 'x']], 'merge' => 'core.merge'],
            ['start->fetch', 'fetch->merge'],
        ));

        $this->openEditor($user, $workflow, 'fetch')->assertInertia(fn (Assert $page) => $page->where('inspector.waitForAll', false)->where('inspector.canWaitForAll', true));
        $this->updateNode($workflow, 'fetch', ['waitForAll' => true]);
        $this->act('patch', 'move', $workflow, ['positions' => [['id' => 'fetch', 'x' => 40, 'y' => 60]]]);
        $this->assertTrue($workflow->refresh()->draft()->node('fetch')->waitForAll);
        $this->assertTrue($workflow->draft()->toArray()['nodes'][1]['wait_for_all']);

        $this->selectNode($workflow, 'merge')->assertInertia(fn (Assert $page) => $page->where('inspector.canWaitForAll', false));
        $this->updateNode($workflow, 'merge', ['waitForAll' => true]);
        $this->selectNode($workflow, 'start')->assertInertia(fn (Assert $page) => $page->where('inspector.canWaitForAll', false));
        $this->assertFalse($workflow->refresh()->draft()->node('merge')->waitForAll);
    }

    public function test_removing_a_switch_case_drops_its_connections_and_moves_later_ones_up(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph(
            ['start' => 'core.manual_trigger', 'route' => ['core.switch', ['value' => 'x', 'cases' => [['value' => 'free'], ['value' => 'pro'], ['value' => 'team']]]],
                'a' => 'core.compose', 'b' => 'core.compose', 'c' => 'core.compose', 'other' => 'core.compose'],
            ['start->route', 'route:case_1->a', 'route:case_2->b', 'route:case_3->c', 'route:default->other'],
        ));
        $this->openEditor($user, $workflow, 'route');

        $this->act('delete', 'nodes.rows.remove', $workflow, ['field' => 'cases', 'index' => 0], ['node' => 'route'])
            ->assertInertiaFlash('removedRow', ['field' => 'cases', 'index' => 0]);

        $graph = $workflow->refresh()->draft();
        $this->assertSame([['value' => 'pro'], ['value' => 'team']], $graph->node('route')->config['cases']);
        $connections = array_map(fn ($edge) => "{$edge->sourcePort}->{$edge->target}", $graph->outgoing('route'));
        sort($connections);
        $this->assertSame(['case_1->b', 'case_2->c', 'default->other'], $connections);
        $this->assertSame(['= pro', '= team', 'default'], array_column($this->canvasNode($workflow, 'route')['data']['ports'], 'label'));
    }

    public function test_an_mcp_server_triggers_tools_take_arguments_and_removing_a_tool_moves_later_outputs_up(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph(
            ['server' => ['core.mcp_server_trigger', ['server_name' => 'desk', 'access' => 'members', 'tools' => [
                ['name' => 'get_order', 'arguments' => []],
                ['name' => 'refund_order', 'arguments' => []],
            ], 'resources' => [['name' => 'Order', 'uri' => 'orders://{id}', 'source' => 'workflow']]]],
                'a' => 'core.compose', 'b' => 'core.compose', 'c' => 'core.compose'],
            ['server:tool_1->a', 'server:tool_2->b', 'server:resource_1->c'],
        ));
        $this->openEditor($user, $workflow, 'server');

        $this->act('post', 'nodes.rows.add', $workflow, ['field' => 'tools.1.arguments'], ['node' => 'server']);
        $tools = $this->editorProps($workflow, 'inspector.form.tools');
        $tools[1]['arguments'][0] = [...$tools[1]['arguments'][0], 'name' => 'order_id', 'required' => true];
        $this->updateNode($workflow, 'server', ['form' => ['tools' => $tools]])->assertSessionHasNoErrors();
        $this->act('post', 'nodes.rows.add', $workflow, ['field' => 'tools.1.arguments'], ['node' => 'server']);
        $this->act('delete', 'nodes.rows.remove', $workflow, ['field' => 'tools.1.arguments', 'index' => 1], ['node' => 'server']);

        $this->assertSame(
            [['name' => 'order_id', 'type' => 'string', 'required' => true]],
            $workflow->refresh()->draft()->node('server')->config['tools'][1]['arguments'],
        );
        $this->assertSame(['get_order', 'refund_order', 'orders://{id}'], array_column($this->canvasNode($workflow, 'server')['data']['ports'], 'label'));

        $this->act('delete', 'nodes.rows.remove', $workflow, ['field' => 'tools', 'index' => 0], ['node' => 'server']);

        $connections = array_map(fn ($edge) => "{$edge->sourcePort}->{$edge->target}", $workflow->refresh()->draft()->outgoing('server'));
        sort($connections);
        $this->assertSame(['resource_1->c', 'tool_1->b'], $connections);
    }

    public function test_an_mcp_server_triggers_entries_fold_to_a_summary_and_a_new_one_opens(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph(
            ['server' => ['core.mcp_server_trigger', ['server_name' => 'desk', 'access' => 'members', 'tools' => [
                ['name' => 'get_order', 'description' => 'One order with its items.', 'effect' => 'read', 'arguments' => [['name' => 'order_id'], ['name' => 'limit']]],
                ['name' => 'refund_order', 'description' => 'Request a refund.', 'effect' => 'destructive', 'arguments' => [['name' => 'order_id']]],
            ], 'resources' => [['name' => 'Order', 'uri' => 'orders://{id}', 'source' => 'workflow']],
                'prompts' => [['name' => 'summarize-order', 'description' => 'Summarize an order.', 'arguments' => [['name' => 'order_id']], 'message' => 'Summarize {order_id}.']]]]],
        ));
        $this->openEditor($user, $workflow, 'server');

        $tools = $this->inspectorField($workflow, 'tools');
        $this->assertTrue($tools['foldRows']);
        $this->assertSame('Add tool', $tools['addLabel']);
        $this->assertSame([['get_order', 'Only reads data · 2 arguments'], ['refund_order', 'Deletes or overwrites data · 1 argument']], array_map(fn (array $row) => [$row['title'], $row['summary']], $tools['rows']));
        $this->assertSame('orders://{id} · The workflow', $this->inspectorField($workflow, 'resources')['rows'][0]['summary']);
        $this->assertSame('Summarize an order. · 1 argument', $this->inspectorField($workflow, 'prompts')['rows'][0]['summary']);
        $this->assertSame('Add prompt', $this->inspectorField($workflow, 'prompts')['addLabel']);

        $this->act('post', 'nodes.rows.add', $workflow, ['field' => 'tools'], ['node' => 'server'])->assertInertiaFlash('openRow', 'tools.2');
        $this->act('delete', 'nodes.rows.remove', $workflow, ['field' => 'tools', 'index' => 0], ['node' => 'server'])->assertInertiaFlash('removedRow', ['field' => 'tools', 'index' => 0]);
        $this->assertSame(['refund_order', __('workflows.editor.untitled')], array_column($this->inspectorField($workflow, 'tools')['rows'], 'title'));
    }

    public function test_an_mcp_server_trigger_shows_its_address_and_how_to_connect_once_published(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph(
            ['server' => ['core.mcp_server_trigger', ['server_name' => 'desk', 'access' => 'members', 'tools' => [['name' => 'get_order', 'arguments' => []]]]]],
        ));

        $this->openEditor($user, $workflow, 'server')->assertInertia(fn (Assert $page) => $page->where('inspector.trigger', ['kind' => 'pending']));
        $this->act('post', 'publish', $workflow)->assertInertiaFlash('toast.variant', 'success');

        $url = $workflow->triggers()->sole()->url();
        $this->reloadEditor($workflow)->assertInertia(fn (Assert $page) => $page
            ->where('inspector.trigger.kind', 'mcp')
            ->where('inspector.trigger.url', $url)
            ->where('inspector.trigger.command', 'claude mcp add --transport http desk '.$url));
    }

    public function test_trigger_other_workflow_does_not_offer_the_workflow_itself(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph(
            ['start' => 'core.manual_trigger', 'call' => 'core.run_workflow'],
            ['start->call'],
        ));
        $other = Workflow::factory()->for($workspace)->create(['name' => 'Billing']);
        Workflow::factory()->create(['name' => 'In another workspace']);

        $this->openEditor($user, $workflow, 'call');

        $this->assertSame([[$other->id, 'Billing']], $this->inspectorField($workflow, 'workflow')['options']);
    }

    public function test_compose_and_conditions_offer_the_data_picker_which_inserts_placeholders(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph(
            ['start' => 'core.manual_trigger', 'build' => ['core.compose', ['template' => 'Hi']], 'check' => ['core.conditional', ['condition' => '{{ true }}']]],
            ['start->build', 'build->check'],
        ));
        $paths = fn (): array => collect($this->editorProps($workflow, 'inspector.picker'))->pluck('items')->flatten(1)->pluck('path')->all();

        $this->openEditor($user, $workflow, 'build');
        $this->assertContains('execution.id', $paths());

        $this->selectNode($workflow, 'check');
        $this->assertContains('nodes.build.output.value', $paths());

        $upper = collect($this->editorProps($workflow, 'functions'))->pluck('items')->flatten(1)->firstWhere('name', 'upper');
        $this->assertSame('text.upper()', $upper['signature']);
    }

    public function test_rows_of_a_templated_list_offer_the_data_picker_but_other_lists_do_not(): void
    {
        $this->registerFixtureNodes();
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph(
            ['start' => 'core.manual_trigger', 'append' => ['row', ['values' => [['value' => '{{ trigger.values.name }}']]]], 'route' => ['core.switch', ['value' => 'x', 'cases' => [['value' => 'pro']]]]],
            ['start->append', 'append->route'],
        ));

        $this->openEditor($user, $workflow, 'append');
        $this->assertTrue($this->inspectorField($workflow, 'values')['pickable']);
        $this->assertNotEmpty($this->editorProps($workflow, 'inspector.picker'));

        $this->selectNode($workflow, 'route');
        $this->assertFalse($this->inspectorField($workflow, 'cases')['pickable']);
    }

    public function test_the_rows_of_a_list_show_the_help_of_their_fields(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph(
            ['start' => 'core.manual_trigger', 'extract' => ['core.extract_html', ['html' => '<p></p>', 'fields' => [['name' => 'link', 'selector' => 'a', 'read' => 'attribute', 'attribute' => 'href', 'all' => false]]]]],
            ['start->extract'],
        ));

        $this->openEditor($user, $workflow, 'extract');
        $help = array_column($this->inspectorField($workflow, 'fields')['fields'], 'description');

        $this->assertContains(__('nodes.extract_html.selector_help'), $help);
        $this->assertContains(__('nodes.extract_html.attribute_help'), $help);
        $this->assertContains(__('nodes.extract_html.every_match_help'), $help);
    }

    public function test_a_json_body_gets_the_json_editor_and_a_raw_body_the_text_editor(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph(
            ['start' => 'core.manual_trigger', 'fetch' => ['core.http_request', ['url' => 'https://api.example.com', 'body_type' => 'json', 'body' => '{"id": {{ trigger.values.id }}}']]],
            ['start->fetch'],
        ));

        $this->openEditor($user, $workflow, 'fetch');
        $this->assertTrue($this->inspectorField($workflow, 'body')['json']);
        $this->assertTrue($this->inspectorField($workflow, 'body')['pickable']);
        $this->assertFalse($this->inspectorField($workflow, 'url')['json']);

        $this->updateNode($workflow, 'fetch', ['form' => ['body_type' => 'raw']]);
        $this->assertFalse($this->inspectorField($workflow, 'body')['json']);
        $this->assertTrue($this->inspectorField($workflow, 'body')['pickable']);
        $this->assertSame('{"id": {{ trigger.values.id }}}', $workflow->refresh()->draft()->node('fetch')->config['body']);
    }

    public function test_a_cron_schedule_is_put_into_words_with_its_next_runs(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-27 15:00', 'UTC'));
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph(
            ['tick' => ['core.schedule_trigger', ['mode' => 'cron', 'cron' => '0 9 * * 1-5', 'timezone' => 'America/New_York']]],
        ));
        $this->openEditor($user, $workflow, 'tick');

        $cron = $this->inspectorField($workflow, 'cron')['cron'];
        $this->assertTrue($cron['valid']);
        $this->assertSame('At 09:00 on weekdays', $cron['description']);
        $this->assertSame('America/New_York', $cron['timezone']);
        $this->assertSame('Mon 30 Nov 2026, 09:00', $cron['nextRuns'][0]);
        $timezones = $this->inspectorField($workflow, 'timezone')['timezones'];
        $this->assertContains('Europe', array_column($timezones, 'label'));
        $this->assertContains('America/New_York', collect($timezones)->pluck('zones')->flatten(1)->pluck(0)->all());

        $this->updateNode($workflow, 'tick', ['form' => ['cron' => 'every day']]);
        $cron = $this->inspectorField($workflow, 'cron')['cron'];
        $this->assertFalse($cron['valid']);
        $this->assertSame([], $cron['nextRuns']);

        $this->updateNode($workflow, 'tick', ['form' => ['cron' => '0 9 * * *', 'timezone' => 'Mars/Olympus']]);
        $cron = $this->inspectorField($workflow, 'cron')['cron'];
        $this->assertSame('Every day at 09:00', $cron['description']);
        $this->assertFalse($cron['knownTimezone']);
        $this->assertSame([['Mars/Olympus', 'Mars/Olympus (not a known time zone)']], $this->inspectorField($workflow, 'timezone')['timezones'][0]['zones']);
    }

    public function test_publishing_refuses_an_invalid_cron_expression_or_time_zone(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph(
            ['tick' => ['core.schedule_trigger', ['mode' => 'cron', 'cron' => 'every day', 'timezone' => 'Mars/Olympus']]],
        ));
        $this->openEditor($user, $workflow);

        $this->act('post', 'publish', $workflow)->assertInertiaFlash('publishErrors', [
            'Node "tick": Not a valid cron expression. Use five parts: minute, hour, day of the month, month, and day of the week.',
            'Node "tick": Mars/Olympus is not a time zone this server knows, such as Europe/London or America/New_York.',
        ]);
        $this->assertNull($workflow->refresh()->published_version_id);
    }

    public function test_the_run_button_explains_itself_only_when_the_draft_differs_from_the_published_version(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph(['start' => 'core.manual_trigger'], []));
        $owner = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();
        app(Workflows::class)->saveDraft($workflow, $workflow->draft());
        app(Workflows::class)->publish($workflow, $owner);

        $this->openEditor($user, $workflow)->assertInertia(fn (Assert $page) => $page
            ->where('can.run', true)
            ->where('workflow.hasUnpublishedChanges', false));

        $this->act('patch', 'move', $workflow, ['positions' => [['id' => 'start', 'x' => 10, 'y' => 10]]]);

        $this->assertTrue($this->editorProps($workflow, 'workflow.hasUnpublishedChanges'));
    }

    public function test_discarding_the_draft_returns_to_the_published_version_and_can_be_undone(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor();
        app(Workflows::class)->saveDraft($workflow, $workflow->draft());
        app(Workflows::class)->publish($workflow, $user);
        $this->openEditor($user, $workflow);
        $this->act('post', 'add', $workflow, ['type' => 'core.compose']);
        $this->assertTrue($workflow->refresh()->hasUnpublishedChanges());

        $this->act('post', 'discard', $workflow)->assertInertiaFlash('toast.variant', 'success');

        $this->assertFalse($workflow->refresh()->hasUnpublishedChanges());
        $this->assertFalse($workflow->draft()->has('compose'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'workflow.draft_discarded']);

        $this->act('post', 'undo', $workflow);
        $this->assertTrue($workflow->refresh()->draft()->has('compose'));
    }

    public function test_viewers_cannot_discard_the_draft(): void
    {
        [$workspace, $workflow] = $this->setUpEditor();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();

        $this->openEditor($viewer, $workflow)->assertInertia(fn (Assert $page) => $page->where('can.edit', false));
        $this->act('post', 'discard', $workflow)->assertForbidden();
    }

    public function test_publish_reports_problems_or_creates_a_version(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph(['start' => 'core.manual_trigger', 'fetch' => 'core.http_request'], ['start->fetch']));
        $this->openEditor($user, $workflow);

        $this->act('post', 'publish', $workflow)->assertInertiaFlash('publishErrors', ['Node "fetch" needs a value for "URL".']);
        $this->assertNull($workflow->refresh()->published_version_id);

        $this->selectNode($workflow, 'fetch');
        $this->updateNode($workflow, 'fetch', ['form' => ['url' => 'https://api.example.com']]);
        $this->act('post', 'publish', $workflow)
            ->assertInertiaFlashMissing('publishErrors')
            ->assertInertiaFlash('toast.variant', 'success');

        $this->assertSame(1, $workflow->refresh()->publishedVersion->number);
        $this->assertFalse($workflow->hasUnpublishedChanges());
    }

    public function test_rollback_republishes_an_old_version_and_resets_the_draft(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor();
        $v1 = app(Workflows::class)->publish($workflow);
        app(Workflows::class)->saveDraft($workflow, $workflow->draft()->withoutNode('check'));
        app(Workflows::class)->publish($workflow->refresh());
        $this->openEditor($user, $workflow);

        $this->act('post', 'rollback', $workflow, [], ['version' => $v1->id])->assertInertiaFlash('toast.variant', 'success');

        $workflow->refresh();
        $this->assertSame(3, $workflow->publishedVersion->number);
        $this->assertTrue($workflow->draft()->has('check'));
    }

    public function test_viewers_cannot_publish_and_editors_can_save_settings(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();

        $this->openEditor($viewer, $workflow);
        $this->act('post', 'publish', $workflow)->assertForbidden();
        $this->saveSettings($workflow, ['name' => 'Sneaky'])->assertForbidden();

        $published = app(Workflows::class)->publish($workflow);
        $this->act('post', 'rollback', $workflow, [], ['version' => $published->id])->assertForbidden();
        $this->assertSame(1, $workflow->versions()->count());

        $this->openEditor($user, $workflow);
        $this->saveSettings($workflow, [
            'name' => 'Renamed',
            'concurrency' => 'skip',
            'customRetention' => true,
            'retentionDays' => 7,
            'customRunLimit' => true,
            'maxRunsPerMinute' => '0',
        ])->assertSessionHasErrors('maxRunsPerMinute');
        $this->saveSettings($workflow, [
            'name' => 'Renamed',
            'concurrency' => 'skip',
            'customRetention' => true,
            'retentionDays' => 7,
            'customRunLimit' => true,
            'maxRunsPerMinute' => '200',
        ])->assertSessionHasNoErrors()->assertInertiaFlash('toast.variant', 'success');

        $workflow->refresh();
        $this->assertSame('Renamed', $workflow->name);
        $this->assertSame('skip', $workflow->concurrency->value);
        $this->assertSame(7, $workflow->retention_days);
        $this->assertSame(200, $workflow->max_runs_per_minute);
    }

    public function test_the_enabled_switch_is_saved_with_the_settings_by_people_who_can_publish(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor();

        $this->openEditor($user, $workflow)->assertInertia(fn (Assert $page) => $page->where('settings.values.enabled', true));

        $this->saveSettings($workflow, ['enabled' => false])->assertSessionHasNoErrors();
        $this->assertFalse($workflow->refresh()->is_enabled);
        $this->assertDatabaseHas('audit_logs', ['action' => 'workflow.disabled', 'workspace_id' => $workspace->id]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'workflow.settings_updated']);

        $this->openEditor($user, $workflow)->assertInertia(fn (Assert $page) => $page->where('settings.values.enabled', false));
        $this->saveSettings($workflow, ['enabled' => true, 'name' => 'Renamed']);
        $this->assertTrue($workflow->refresh()->is_enabled);
        $this->assertDatabaseHas('audit_logs', ['action' => 'workflow.enabled', 'workspace_id' => $workspace->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'workflow.settings_updated', 'workspace_id' => $workspace->id]);
    }

    public function test_people_who_cannot_publish_cannot_turn_a_workflow_off(): void
    {
        [$workspace, $workflow] = $this->setUpEditor();
        $editor = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();
        Gate::before(fn (User $user, string $ability) => $user->is($editor) && $ability === 'publish-workflows' ? false : null);

        $this->openEditor($editor, $workflow);
        $this->saveSettings($workflow, ['name' => 'Renamed'])->assertSessionHasNoErrors();
        $this->assertSame('Renamed', $workflow->refresh()->name);

        $this->saveSettings($workflow, ['enabled' => false])->assertForbidden();
        $this->assertTrue($workflow->refresh()->is_enabled);
    }

    public function test_publishing_leaves_a_disabled_workflow_disabled(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor();
        $workflow->forceFill(['is_enabled' => false])->save();
        $this->openEditor($user, $workflow);

        $this->act('post', 'publish', $workflow)->assertSessionHasNoErrors()->assertInertiaFlashMissing('publishErrors');

        $this->assertNotNull($workflow->refresh()->published_version_id);
        $this->assertFalse($workflow->is_enabled);
    }

    public function test_the_palette_leaves_out_sticky_notes_which_come_from_the_context_menu(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor();

        $types = collect($this->openEditor($user, $workflow)->assertOk()->inertiaProps('palette'))->pluck('items')->flatten(1)->pluck('type');

        $this->assertContains('core.http_request', $types);
        $this->assertNotContains('core.note', $types);
    }

    public function test_the_palette_nests_an_apps_triggers_under_triggers_in_a_group_named_for_the_app(): void
    {
        $this->app->register(AcmeServiceProvider::class);
        [$workspace, $workflow, $user] = $this->setUpEditor();

        $palette = collect($this->openEditor($user, $workflow)->inertiaProps('palette'))->keyBy('key');
        $types = fn (string $folder) => array_column($palette[$folder]['items'], 'type');

        $this->assertSame('Triggers', $palette['']['groups'][0]['name']);
        $this->assertContains('Triggers › Acme', array_column($palette['Triggers']['groups'], 'key'));
        $this->assertSame(['core.manual_trigger', 'core.webhook_trigger', 'core.schedule_trigger', 'core.form_trigger', 'core.feed_trigger', 'core.s3_trigger', 'core.mcp_server_trigger'], $types('Triggers'));
        $this->assertSame(['acme.tick'], $types('Triggers › Acme'));
        $this->assertSame(['acme.ping'], $types('Acme'));
    }

    public function test_a_sticky_note_goes_where_the_canvas_was_clicked_and_its_text_and_color_save(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor();
        $this->openEditor($user, $workflow, 'check');

        $this->act('post', 'add', $workflow, ['type' => 'core.note', 'position' => ['x' => 500, 'y' => 400]]);
        $this->assertSame('note', $this->selectedNode($workflow));
        $this->updateNode($workflow, 'note', ['form' => ['text' => "Ask finance before\nchanging the limit"]]);
        $this->updateNode($workflow, 'note', ['form' => ['color' => 'blue']]);
        $this->updateNode($workflow, 'note', ['form' => ['opacity' => '50']]);

        $graph = $workflow->refresh()->draft_graph;
        $note = collect($graph['nodes'])->firstWhere('id', 'note');
        $this->assertSame(['text' => "Ask finance before\nchanging the limit", 'color' => 'blue', 'opacity' => '50'], $note['config']);
        $this->assertEquals(['x' => 390, 'y' => 370], $note['position']);
        $this->assertSame([], collect($graph['edges'])->filter(fn (array $edge) => $edge['target'] === 'note')->all());

        $canvasNote = $this->canvasNode($workflow, 'note');
        $this->assertSame('note', $canvasNote['type']);
        $this->assertTrue($canvasNote['data']['isNote']);
        $this->assertSame("Ask finance before\nchanging the limit", $canvasNote['data']['text']);
        $this->assertSame(50, $canvasNote['data']['opacity']);
        $this->assertFalse($canvasNote['connectable']);
    }

    public function test_sticky_notes_cannot_be_connected_and_never_run(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph(
            ['start' => 'core.manual_trigger', 'fetch' => ['core.http_request', ['url' => 'https://api.example.com']], 'note' => ['core.note', ['text' => 'Hi']]],
            ['start->fetch'],
        ));
        $this->openEditor($user, $workflow);

        $this->act('post', 'connect', $workflow, ['source' => 'fetch', 'sourceHandle' => 'main', 'target' => 'note'])
            ->assertInertiaFlash('toast', ['text' => 'Sticky notes cannot be connected.', 'variant' => 'danger']);
        $this->assertSame([], $workflow->refresh()->draft()->incoming('note'));

        $this->assertContains('Sticky notes cannot be connected.', app(GraphValidator::class)->validate(WorkflowGraph::fromArray($this->graph(
            ['start' => 'core.manual_trigger', 'note' => ['core.note', ['text' => 'Hi']]],
            ['start->note'],
        ))));

        $published = $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'done' => ['core.compose', ['template' => 'ok']], 'note' => ['core.note', ['text' => 'Hi']]],
            ['start->done'],
        ), $workspace);
        $execution = $this->runWorkflow($published);

        $this->assertSame(['start', 'done'], $this->nodesRun($execution));
        $runNote = collect(app(RunCanvas::class)->toCanvas($execution->refresh(), $execution->steps)['nodes'])->firstWhere('id', 'note');
        $this->assertArrayNotHasKey('status', $runNote['data']);
    }

    public function test_sticky_note_text_is_shown_as_markdown_without_scripts_or_unsafe_links(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph(
            ['start' => 'core.manual_trigger', 'note' => ['core.note', ['text' => "# Refunds\n**Ask** finance\nfirst\n\n- [x] checked\n\n[Policy](https://wiki.example.com/refunds) <script>alert(1)</script> [trap](javascript:alert(1))"]]],
        ));
        $this->openEditor($user, $workflow);

        $html = $this->canvasNode($workflow, 'note')['data']['html'];

        $this->assertStringContainsString('<h1>Refunds</h1>', $html);
        $this->assertStringContainsString("<strong>Ask</strong> finance<br>\nfirst", $html);
        $this->assertStringContainsString('<input checked="" disabled="" type="checkbox"> checked', $html);
        $this->assertStringContainsString('<a rel="noopener noreferrer" target="_blank" href="https://wiki.example.com/refunds">Policy</a>', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('javascript:', $html);
    }

    public function test_a_sticky_note_takes_a_preset_or_a_hex_color_and_anything_else_falls_back_to_yellow(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph(
            ['start' => 'core.manual_trigger', 'note' => ['core.note', ['text' => 'Hi']]],
        ));
        $this->openEditor($user, $workflow, 'note');
        $colorOf = function (string $color) use ($workflow): array {
            $this->updateNode($workflow, 'note', ['form' => ['color' => $color]]);

            return $this->canvasNode($workflow, 'note')['data'];
        };

        $this->assertSame(['blue', null], [$colorOf('blue')['color'], $colorOf('blue')['custom']]);
        $this->assertSame(['fill' => '#1e3a8a', 'line' => '#9aa6ca', 'ink' => '#fafaf9'], $colorOf('#1E3A8A')['custom']);
        $this->assertSame(['fill' => '#ffffff', 'line' => '#ffffff', 'ink' => '#1c1917'], $colorOf('#FFF')['custom']);
        $this->assertSame(['yellow', null], [$colorOf('red')['color'], $colorOf('red')['custom']]);
    }

    public function test_node_settings_are_split_into_settings_behavior_and_outputs_tabs(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor();

        $this->openEditor($user, $workflow, 'fetch')->assertInertia(fn (Assert $page) => $page
            ->where('inspector.node', 'fetch')
            ->where('inspector.kind', 'action')
            ->where('inspector.tabs', ['settings', 'behavior', 'outputs', 'masking'])
            ->where('inspector.fields', fn ($fields) => collect($fields)->contains('name', 'url')));
        $this->assertContains('status', array_column($this->editorProps($workflow, 'inspector.outputs'), 'name'));
    }

    public function test_a_trigger_has_no_behavior_tab_and_a_node_without_fields_or_outputs_has_no_settings_or_masking_tab(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph(
            ['start' => 'core.manual_trigger', 'fetch' => ['core.http_request', ['url' => 'x']], 'merge' => 'core.merge', 'stop' => 'core.terminate'],
            ['start->fetch', 'fetch->merge', 'merge->stop'],
        ));
        $this->openEditor($user, $workflow);

        $this->selectNode($workflow, 'start')->assertInertia(fn (Assert $page) => $page->where('inspector.kind', 'trigger')->where('inspector.tabs', ['settings', 'outputs', 'masking']));
        $this->selectNode($workflow, 'merge')->assertInertia(fn (Assert $page) => $page->where('inspector.tabs', ['behavior', 'outputs', 'masking']));
        $this->selectNode($workflow, 'stop')->assertInertia(fn (Assert $page) => $page->where('inspector.tabs', ['settings', 'behavior', 'outputs']));
    }

    public function test_node_problems_are_shown_with_its_settings(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph(
            ['start' => 'core.manual_trigger', 'build' => ['core.compose', ['template' => '{{ vars.missing }}']]],
            ['start->build'],
        ));

        $this->openEditor($user, $workflow, 'build');

        $this->assertNotEmpty($this->editorProps($workflow, 'inspector.problems'));
    }

    public function test_viewers_see_every_tab_of_node_settings_read_only(): void
    {
        [$workspace, $workflow] = $this->setUpEditor();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();

        $this->openEditor($viewer, $workflow, 'fetch')->assertInertia(fn (Assert $page) => $page
            ->where('can.edit', false)
            ->where('inspector.tabs', ['settings', 'behavior', 'outputs', 'masking'])
            ->where('inspector.fields', fn ($fields) => collect($fields)->contains('name', 'url')));

        $this->updateNode($workflow, 'fetch', ['nodeName' => 'Sneaky'])->assertForbidden();
        $this->assertSame('fetch', $workflow->refresh()->draft()->node('fetch')->name);
    }

    public function test_retries_are_off_until_turned_on_and_turning_them_off_clears_them(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor();
        $retryOf = fn () => collect($workflow->refresh()->draft_graph['nodes'])->firstWhere('id', 'fetch')['retry'] ?? null;

        $this->openEditor($user, $workflow, 'fetch')->assertInertia(fn (Assert $page) => $page->where('inspector.retryEnabled', false));
        $this->updateNode($workflow, 'fetch', ['retryEnabled' => true]);
        $this->assertTrue($this->editorProps($workflow, 'inspector.retryEnabled'));
        $this->assertSame(['max_retries' => 3, 'backoff_seconds' => 30], $retryOf());

        $this->updateNode($workflow, 'fetch', ['retry' => ['max_retries' => 5]]);
        $this->selectNode($workflow, null);
        $this->selectNode($workflow, 'fetch')->assertInertia(fn (Assert $page) => $page->where('inspector.retryEnabled', true));
        $this->assertSame(5, $retryOf()['max_retries']);

        $this->updateNode($workflow, 'fetch', ['retryEnabled' => false]);
        $this->assertFalse($this->editorProps($workflow, 'inspector.retryEnabled'));
        $this->assertNull($retryOf());
    }

    public function test_changing_a_node_id_moves_its_connections_and_rewrites_references_to_it(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph(
            [
                'start' => 'core.manual_trigger',
                'fetch' => ['core.http_request', ['url' => 'https://api.example.com']],
                'fetch_2' => ['core.http_request', ['url' => '{{ nodes.fetch_2.output.url }}', 'headers' => ['X-Id' => "{{ nodes['fetch'].output.id }}", 'X-Raw' => '{{ nodes["fetch"]?.output }}']]],
                'check' => ['core.conditional', ['condition' => '{{ nodes.fetch.output.status == 200 and nodes?.fetch.output.ok }}']],
                'filter' => ['core.filter', ['items' => '{{ nodes.fetch.output.body.items }}', 'condition' => '{{ item.id == nodes.fetch.output.id and item.nodes.fetch }}']],
            ],
            ['start->fetch', 'fetch->check', 'check:true->filter', 'fetch->fetch_2'],
        ));
        $this->openEditor($user, $workflow, 'fetch');

        $this->act('patch', 'nodes.id', $workflow, ['newNodeId' => ' lookup '], ['node' => 'fetch'])
            ->assertSessionHasNoErrors()
            ->assertRedirect($this->editorUrl($workflow, 'lookup'))
            ->assertInertiaFlash('selectNodes', ['lookup'])
            ->assertInertiaFlash('toast.variant', 'success');
        $this->assertSame('lookup', $this->selectedNode($workflow));
        $this->assertSame('lookup', $this->editorProps($workflow, 'inspector.node'));

        $graph = $workflow->refresh()->draft();
        $this->assertFalse($graph->has('fetch'));
        $this->assertSame('https://api.example.com', $graph->node('lookup')->config['url']);
        $this->assertTrue($graph->hasEdge('start', 'main', 'lookup'));
        $this->assertTrue($graph->hasEdge('lookup', 'main', 'check'));
        $this->assertTrue($graph->hasEdge('lookup', 'main', 'fetch_2'));
        $this->assertSame('{{ nodes.lookup.output.status == 200 and nodes?.lookup.output.ok }}', $graph->node('check')->config['condition']);
        $this->assertSame('{{ item.id == nodes.lookup.output.id and item.nodes.fetch }}', $graph->node('filter')->config['condition'], 'a key named after the node is left alone');
        $this->assertSame(['X-Id' => "{{ nodes['lookup'].output.id }}", 'X-Raw' => '{{ nodes["lookup"]?.output }}'], $graph->node('fetch_2')->config['headers']);
        $this->assertSame('{{ nodes.fetch_2.output.url }}', $graph->node('fetch_2')->config['url'], 'a longer id that starts the same is left alone');
        $this->assertSame([], app(GraphValidator::class)->validate($graph));

        $this->act('post', 'undo', $workflow);
        $this->assertTrue($workflow->refresh()->draft()->has('fetch'));
    }

    public function test_a_node_id_must_be_free_and_valid_and_triggers_keep_theirs(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor();
        $original = $workflow->draft_graph;
        $this->openEditor($user, $workflow, 'fetch');
        $rename = fn (string $node, string $id) => $this->act('patch', 'nodes.id', $workflow, ['newNodeId' => $id], ['node' => $node]);

        $rename('fetch', 'check')->assertSessionHasErrors(['newNodeId' => 'Another node already uses the ID check.']);
        $rename('fetch', '2fetch')->assertSessionHasErrors('newNodeId');
        $rename('fetch', 'fetch-order')->assertSessionHasErrors('newNodeId');
        $rename('fetch', str_repeat('a', 65))->assertSessionHasErrors('newNodeId');

        $this->selectNode($workflow, 'start')->assertInertia(fn (Assert $page) => $page->where('inspector.kind', 'trigger'));
        $rename('start', 'begin')->assertSessionHasErrors('newNodeId');

        $this->assertSame($original, $workflow->refresh()->draft_graph);
    }

    public function test_viewers_cannot_change_a_node_id(): void
    {
        [$workspace, $workflow] = $this->setUpEditor();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();

        $this->openEditor($viewer, $workflow, 'fetch')->assertInertia(fn (Assert $page) => $page->where('can.edit', false));
        $this->act('patch', 'nodes.id', $workflow, ['newNodeId' => 'lookup'], ['node' => 'fetch'])->assertForbidden();

        $this->assertTrue($workflow->refresh()->draft()->has('fetch'));
    }

    public function test_a_webhook_or_form_trigger_shows_its_url_once_published_and_workflow_settings_do_not(): void
    {
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph([
            'hook' => ['core.webhook_trigger', ['method' => 'POST', 'verification' => 'none']],
            'signup' => ['core.form_trigger', ['title' => 'Signup', 'access' => 'public', 'fields' => [['name' => 'email', 'label' => 'Email', 'type' => 'email']]]],
        ]));

        $this->openEditor($user, $workflow, 'hook')->assertInertia(fn (Assert $page) => $page->where('inspector.trigger', ['kind' => 'pending']));

        app(Workflows::class)->publish($workflow, $user);
        $hookUrl = $workflow->triggers()->where('node_id', 'hook')->sole()->url();
        $formUrl = $workflow->triggers()->where('node_id', 'signup')->sole()->url();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();

        $this->openEditor($viewer, $workflow)->assertInertia(fn (Assert $page) => $page->where('inspector', null));
        $this->selectNode($workflow, 'hook')->assertInertia(fn (Assert $page) => $page->where('inspector.trigger', ['kind' => 'url', 'url' => $hookUrl, 'label' => 'Webhook URL']));
        $this->selectNode($workflow, 'signup')->assertInertia(fn (Assert $page) => $page->where('inspector.trigger', ['kind' => 'url', 'url' => $formUrl, 'label' => 'Form URL']));
    }

    public function test_an_event_trigger_shows_how_its_events_are_arriving(): void
    {
        $this->app->register(AcmeServiceProvider::class);
        [$workspace, $workflow, $user] = $this->setUpEditor($this->graph(['rows' => 'acme.tick']));
        $trigger = WorkflowTrigger::query()->create(['workflow_id' => $workflow->id, 'workspace_id' => $workspace->id, 'node_id' => 'rows', 'type' => WorkflowTrigger::POLL, 'state' => ['checked_at' => now()->subMinutes(3)->toIso8601String()]]);

        $this->openEditor($user, $workflow)->assertInertia(fn (Assert $page) => $page->where('inspector', null));
        $this->selectNode($workflow, 'rows')->assertInertia(fn (Assert $page) => $page->where('inspector.trigger', ['kind' => 'event', 'error' => false, 'text' => 'Last checked 3 minutes ago.']));

        $trigger->update(['state' => ['error' => 'The sheet is gone.']]);
        $this->selectNode($workflow, 'rows')->assertInertia(fn (Assert $page) => $page->where('inspector.trigger', ['kind' => 'event', 'error' => true, 'text' => 'Not working: The sheet is gone.']));
    }
}
