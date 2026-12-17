<?php

namespace Tests\Feature\Api;

use App\Enums\WorkspaceRole;
use App\Mcp\Servers\WorkflowServer;
use App\Mcp\Tools\CancelRun;
use App\Mcp\Tools\CreateWorkflow;
use App\Mcp\Tools\GetNodeCatalog;
use App\Mcp\Tools\GetRun;
use App\Mcp\Tools\GetWorkflow;
use App\Mcp\Tools\GetWorkspaceOptions;
use App\Mcp\Tools\ListRuns;
use App\Mcp\Tools\ListWorkflows;
use App\Mcp\Tools\ListWorkspaces;
use App\Mcp\Tools\StartRun;
use App\Mcp\Tools\TestDraft;
use App\Mcp\Tools\UpdateDraft;
use App\Models\ApiAction;
use App\Models\ApiImport;
use App\Models\AuditLog;
use App\Models\Credential;
use App\Models\Execution;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Services\WorkflowApi;
use App\Support\RunChain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Passport\Passport;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class McpServerTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    private Workspace $workspace;

    private Workflow $workflow;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerFixtureNodes();
        $this->workspace = Workspace::factory()->create(['name' => 'Ops']);
        $this->workflow = $this->publishedWorkflow($this->graph(
            ['start' => ['core.manual_trigger', ['fields' => [['name' => 'order', 'label' => 'Order', 'type' => 'number', 'required' => true]]]], 'wait' => 'pause'],
            ['start->wait'],
        ), $this->workspace);
    }

    /**
     * @param  list<string>  $scopes
     */
    private function member(WorkspaceRole $role = WorkspaceRole::Editor, array $scopes = [WorkflowApi::SCOPE_MCP]): User
    {
        $user = User::factory()->memberOf($this->workspace, $role)->create();
        Passport::actingAs($user, $scopes);

        return $user;
    }

    public function test_the_endpoint_asks_mcp_clients_to_authenticate_through_oauth(): void
    {
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized();
        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertOk()->assertJsonPath('scopes_supported', ['mcp:use']);
    }

    public function test_finds_a_workflow_and_starts_and_follows_a_run(): void
    {
        $user = $this->member();
        $server = WorkflowServer::actingAs($user);

        $server->tool(ListWorkspaces::class)->assertOk()->assertSee($this->workspace->slug);
        $server->tool(ListWorkflows::class, ['workspace' => $this->workspace->slug])->assertOk()->assertSee([$this->workflow->id, '"name":"order"']);
        $server->tool(GetWorkflow::class, ['workspace' => $this->workspace->slug, 'workflow' => $this->workflow->id])->assertOk()->assertSee(['"published_version":1', '"definition":{']);

        $server->tool(StartRun::class, ['workspace' => $this->workspace->slug, 'workflow' => $this->workflow->id, 'input' => ['order' => 7]])
            ->assertOk()->assertSee(['"status":"waiting"', '"trigger_type":"api"']);
        $run = Execution::sole();
        $this->assertSame($user->id, $run->triggered_by);

        $server->tool(ListRuns::class, ['workspace' => $this->workspace->slug, 'status' => 'waiting'])->assertOk()->assertSee([$run->id, '"last_page":1']);
        $server->tool(GetRun::class, ['workspace' => $this->workspace->slug, 'run' => $run->id])->assertOk()->assertSee('"node_id":"wait"');
        $server->tool(CancelRun::class, ['workspace' => $this->workspace->slug, 'run' => $run->id])->assertOk()->assertSee('"status":"cancelled"');
    }

    public function test_a_run_started_by_one_of_this_installs_runs_continues_its_chain(): void
    {
        $this->member();
        $parent = $this->runWorkflow($this->publishedWorkflow($this->graph(['start' => 'core.manual_trigger']), $this->workspace));

        $response = $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'start-run', 'arguments' => ['workspace' => $this->workspace->slug, 'workflow' => $this->workflow->id, 'input' => ['order' => 7]]],
        ], [RunChain::HEADER => RunChain::headerFor($parent)]);

        $run = json_decode($response->json('result.content.0.text'), true);
        $this->assertSame(2, Execution::find($run['data']['id'])->chain_depth);
    }

    public function test_get_run_includes_the_runs_workflow_variables(): void
    {
        $workflow = $this->publishedWorkflow([
            ...$this->graph(
                ['start' => 'core.manual_trigger', 'add' => ['core.variable_update', ['variable' => 'attempts', 'operation' => 'increment', 'amount' => 2]]],
                ['start->add'],
            ),
            'variables' => [['name' => 'attempts', 'type' => 'number', 'value' => '1']],
        ], $this->workspace);
        $run = $this->runWorkflow($workflow);

        WorkflowServer::actingAs($this->member())
            ->tool(GetRun::class, ['workspace' => $this->workspace->slug, 'run' => $run->id])
            ->assertOk()->assertSee('"variables":{"attempts":3}');
    }

    public function test_get_run_gives_a_run_without_variables_an_empty_object_as_the_rest_api_does(): void
    {
        $run = $this->runWorkflow($this->publishedWorkflow($this->graph(['start' => 'core.manual_trigger']), $this->workspace));

        WorkflowServer::actingAs($this->member())
            ->tool(GetRun::class, ['workspace' => $this->workspace->slug, 'run' => $run->id])
            ->assertOk()->assertSee('"variables":{}');
    }

    public function test_errors_come_back_as_tool_errors(): void
    {
        $server = WorkflowServer::actingAs($this->member(WorkspaceRole::Viewer));

        $server->tool(StartRun::class, ['workspace' => $this->workspace->slug, 'workflow' => $this->workflow->id, 'input' => ['order' => 1]])
            ->assertHasErrors(['Your role in this workspace doesn\'t allow this.']);
        $server->tool(GetRun::class, ['workspace' => $this->workspace->slug, 'run' => 'missing'])
            ->assertHasErrors(['Execution not found, or you can\'t see it.']);
        $server->tool(ListRuns::class, ['workspace' => 'elsewhere'])
            ->assertHasErrors(['Workspace not found, or you can\'t see it.']);
    }

    public function test_a_personal_token_is_limited_to_its_scopes(): void
    {
        $server = WorkflowServer::actingAs($this->member(scopes: [WorkflowApi::SCOPE_RUNS_READ]));

        $server->tool(ListRuns::class, ['workspace' => $this->workspace->slug])->assertOk();
        $server->tool(StartRun::class, ['workspace' => $this->workspace->slug, 'workflow' => $this->workflow->id, 'input' => ['order' => 1]])
            ->assertHasErrors(['This token doesn\'t have the runs:write scope.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function definition(): array
    {
        return [
            'format' => 'wag.run/workflow',
            'version' => 1,
            'name' => 'Invoice approval',
            'description' => 'Asks finance to approve an invoice.',
            'concurrency' => 'skip',
            'graph' => $this->graph(['start' => 'core.manual_trigger', 'wait' => 'pause'], ['start->wait']),
        ];
    }

    public function test_the_catalog_lists_node_types_briefly_and_describes_the_ones_asked_for(): void
    {
        $server = WorkflowServer::actingAs($this->member(WorkspaceRole::Viewer));

        $server->tool(GetNodeCatalog::class, ['workspace' => $this->workspace->slug])
            ->assertOk()->assertSee(['"type":"core.approval"', '"kind":"trigger"'])->assertDontSee(['"inputs"', 'core.note']);
        $server->tool(GetNodeCatalog::class, ['workspace' => $this->workspace->slug, 'types' => ['core.approval']])
            ->assertOk()->assertSee(['"inputs":[', '"name":"approvers"', '"ports":["approved","rejected"'])->assertDontSee('core.manual_trigger');
        $server->tool(GetNodeCatalog::class, ['workspace' => $this->workspace->slug, 'types' => ['core.nope']])
            ->assertHasErrors(['This workspace has no node type named: core.nope.']);
    }

    public function test_the_catalog_includes_the_actions_and_triggers_of_apis_the_organization_imported(): void
    {
        $import = ApiImport::factory()->for($this->workspace->organization)->create(['slug' => 'helpdesk', 'name' => 'Helpdesk']);
        ApiAction::factory()->for($import, 'import')->create(['key' => 'create_ticket', 'label' => 'Create ticket', 'method' => 'POST', 'path' => '/tickets']);
        ApiAction::factory()->for($import, 'import')->create(['key' => 'list_tickets', 'label' => 'List tickets', 'enabled' => false, 'trigger_enabled' => true]);
        ApiAction::factory()->for($import, 'import')->create(['key' => 'close_ticket', 'label' => 'Close ticket', 'enabled' => false]);
        ApiAction::factory()->for(ApiImport::factory()->create(['slug' => 'elsewhere']), 'import')->create(['key' => 'theirs']);
        $server = WorkflowServer::actingAs($this->member(WorkspaceRole::Viewer));

        $server->tool(GetNodeCatalog::class, ['workspace' => $this->workspace->slug])
            ->assertOk()->assertSee(['"type":"api.helpdesk.create_ticket"', '"label":"Create ticket"'])->assertDontSee(['close_ticket', 'api.elsewhere.theirs', '"type":"api.operation"', '"type":"api.trigger"', '"type":"api.helpdesk.list_tickets"'])
            ->assertSee(['"type":"api.helpdesk.list_tickets.new_item"', '"label":"New item in List tickets"', '"kind":"trigger"', '"group":"Triggers › Helpdesk"'], false);
        $server->tool(GetNodeCatalog::class, ['workspace' => $this->workspace->slug, 'types' => ['api.helpdesk.create_ticket']])
            ->assertOk()->assertSee(['"type":"api.helpdesk.create_ticket"', '"inputs":['])->assertDontSee('"type":"api.action"');
        $server->tool(GetNodeCatalog::class, ['workspace' => $this->workspace->slug, 'types' => ['api.helpdesk.close_ticket', 'api.elsewhere.theirs']])
            ->assertHasErrors(['This workspace has no node type named: api.helpdesk.close_ticket, api.elsewhere.theirs.']);
    }

    public function test_workspace_options_name_people_authentication_settings_and_secret_keys_without_values(): void
    {
        $user = $this->member(WorkspaceRole::Viewer);
        $credential = $this->workspace->credentials()->forceCreate(['type' => 'bearer', 'description' => 'Helpdesk', 'config' => ['token' => 'tok-very-secret']]);
        $this->workspace->secrets()->create(['key' => 'HELPDESK_TOKEN', 'value' => 'shh-very-secret', 'description' => 'For the helpdesk']);

        WorkflowServer::actingAs($user)->tool(GetWorkspaceOptions::class, ['workspace' => $this->workspace->slug])
            ->assertOk()
            ->assertSee(['"email":"'.$user->email.'"', '"role":"viewer"', '"id":"'.$credential->id.'"', '"description":"Helpdesk"', '"key":"HELPDESK_TOKEN"'])
            ->assertDontSee(['tok-very-secret', 'shh-very-secret']);
    }

    public function test_creates_a_workflow_as_an_unpublished_draft_and_lists_its_problems(): void
    {
        $user = $this->member();
        $definition = $this->definition();
        $definition['graph']['nodes'][] = ['id' => 'mystery', 'type' => 'core.nope', 'name' => 'Mystery'];

        WorkflowServer::actingAs($user)->tool(CreateWorkflow::class, ['workspace' => $this->workspace->slug, 'definition' => $definition])
            ->assertOk()
            ->assertSee(['"name":"Invoice approval"', '"published_version":null', '"draft_revision":', '"definition":{', '"problems":[', 'unknown type [core.nope]']);

        $workflow = $this->workspace->workflows()->where('name', 'Invoice approval')->sole();
        $this->assertNull($workflow->published_version_id);
        $this->assertSame($user->id, $workflow->owner_id);
        $this->assertSame('skip', $workflow->concurrency->value);
        $this->assertTrue($workflow->draft()->has('wait'));
        $this->assertTrue(AuditLog::query()->where('action', 'workflow.imported')->where('user_id', $user->id)->exists());
    }

    public function test_a_created_workflow_leaves_out_authentication_settings_of_another_workspace(): void
    {
        $elsewhere = Credential::factory()->create();
        $definition = $this->definition();
        $definition['graph']['nodes'][] = ['id' => 'call', 'type' => 'core.http_request', 'name' => 'Call', 'config' => ['url' => 'https://example.com', 'credential' => $elsewhere->id]];

        WorkflowServer::actingAs($this->member())->tool(CreateWorkflow::class, ['workspace' => $this->workspace->slug, 'definition' => $definition])->assertOk();

        $this->assertArrayNotHasKey('credential', $this->workspace->workflows()->where('name', 'Invoice approval')->sole()->draft()->node('call')->config);
    }

    public function test_updates_a_draft_without_publishing_it(): void
    {
        $server = WorkflowServer::actingAs($this->member());
        $graph = $this->graph(['start' => 'core.manual_trigger', 'wait' => 'pause', 'again' => 'pause'], ['start->wait', 'wait->again']);

        $server->tool(UpdateDraft::class, ['workspace' => $this->workspace->slug, 'workflow' => $this->workflow->id, 'revision' => $this->workflow->draft_revision, 'graph' => $graph])
            ->assertOk()->assertSee(['"published_version":1', '"draft_revision":'.($this->workflow->draft_revision + 1), '"id":"again"', '"problems":[]']);

        $this->workflow->refresh();
        $this->assertTrue($this->workflow->draft()->has('again'));
        $this->assertFalse($this->workflow->publishedVersion->toGraph()->has('again'));
        $this->assertSame(1, $this->workflow->versions()->count());
    }

    public function test_an_update_on_top_of_an_old_revision_saves_nothing(): void
    {
        $server = WorkflowServer::actingAs($this->member());
        $stale = $this->workflow->draft_revision;
        $this->workflow->forceFill(['draft_graph' => $this->graph(['start' => 'core.manual_trigger'])])->save();

        $server->tool(UpdateDraft::class, ['workspace' => $this->workspace->slug, 'workflow' => $this->workflow->id, 'revision' => $stale, 'graph' => $this->graph(['start' => 'core.manual_trigger', 'mine' => 'pause'])])
            ->assertHasErrors([__('api.draft_changed')]);
        $server->tool(UpdateDraft::class, ['workspace' => $this->workspace->slug, 'workflow' => $this->workflow->id, 'revision' => $stale + 1, 'graph' => ['name' => 'no nodes']])
            ->assertHasErrors(['The file has no workflow graph.']);

        $this->assertFalse($this->workflow->refresh()->draft()->has('mine'));
    }

    public function test_changing_workflows_needs_the_editor_role_and_the_write_scope(): void
    {
        $viewer = WorkflowServer::actingAs($this->member(WorkspaceRole::Viewer));
        $viewer->tool(CreateWorkflow::class, ['workspace' => $this->workspace->slug, 'definition' => $this->definition()])
            ->assertHasErrors(['Your role in this workspace doesn\'t allow this.']);
        $viewer->tool(UpdateDraft::class, ['workspace' => $this->workspace->slug, 'workflow' => $this->workflow->id, 'revision' => $this->workflow->draft_revision, 'graph' => $this->graph(['start' => 'core.manual_trigger'])])
            ->assertHasErrors(['Your role in this workspace doesn\'t allow this.']);

        $reader = WorkflowServer::actingAs($this->member(scopes: [WorkflowApi::SCOPE_WORKFLOWS_READ]));
        $reader->tool(GetNodeCatalog::class, ['workspace' => $this->workspace->slug])->assertOk();
        $reader->tool(CreateWorkflow::class, ['workspace' => $this->workspace->slug, 'definition' => $this->definition()])
            ->assertHasErrors(['This token doesn\'t have the workflows:write scope.']);

        $this->assertSame(1, $this->workspace->workflows()->count());
    }

    public function test_tests_a_draft_that_was_never_published(): void
    {
        $user = $this->member();
        $server = WorkflowServer::actingAs($user);
        $server->tool(CreateWorkflow::class, ['workspace' => $this->workspace->slug, 'definition' => [
            ...$this->definition(),
            'graph' => $this->graph(['start' => ['core.manual_trigger', ['fields' => [['name' => 'order', 'label' => 'Order', 'type' => 'number', 'required' => true]]]], 'wait' => 'pause'], ['start->wait']),
        ]])->assertOk();
        $workflow = $this->workspace->workflows()->where('name', 'Invoice approval')->sole();

        $server->tool(TestDraft::class, ['workspace' => $this->workspace->slug, 'workflow' => $workflow->id])
            ->assertHasErrors(['The Order field is required.']);
        $server->tool(TestDraft::class, ['workspace' => $this->workspace->slug, 'workflow' => $workflow->id, 'input' => ['order' => 7]])
            ->assertOk()->assertSee(['"status":"waiting"', '"is_test":true', '"order":7']);

        $run = $workflow->executions()->sole();
        $this->assertTrue($run->version->is_draft);
        $this->assertSame($user->id, $run->triggered_by);
        $this->assertNull($workflow->refresh()->published_version_id);
    }

    public function test_a_draft_without_a_manual_trigger_is_tested_with_sample_data(): void
    {
        $this->workflow->forceFill(['draft_graph' => $this->graph(['hook' => 'core.webhook_trigger', 'wait' => 'pause'], ['hook->wait'])])->save();

        WorkflowServer::actingAs($this->member())
            ->tool(TestDraft::class, ['workspace' => $this->workspace->slug, 'workflow' => $this->workflow->id, 'payload' => ['body' => ['ticket' => 41]]])
            ->assertOk()->assertSee('"ticket":41');

        $this->assertTrue($this->workflow->executions()->sole()->version->is_draft);
    }

    public function test_a_draft_with_problems_or_a_person_who_cant_edit_starts_no_test(): void
    {
        $this->workflow->forceFill(['draft_graph' => $this->graph(['start' => 'core.manual_trigger', 'mystery' => 'core.nope'], ['start->mystery'])])->save();
        $arguments = ['workspace' => $this->workspace->slug, 'workflow' => $this->workflow->id, 'input' => ['order' => 1]];

        WorkflowServer::actingAs($this->member())->tool(TestDraft::class, $arguments)->assertHasErrors(['Node "mystery" has an unknown type [core.nope].']);
        WorkflowServer::actingAs($this->member(WorkspaceRole::Viewer))->tool(TestDraft::class, $arguments)->assertHasErrors(['Your role in this workspace doesn\'t allow this.']);
        WorkflowServer::actingAs($this->member(scopes: [WorkflowApi::SCOPE_WORKFLOWS_WRITE]))->tool(TestDraft::class, $arguments)->assertHasErrors(['This token doesn\'t have the runs:write scope.']);

        $this->assertSame(0, $this->workflow->executions()->count());
    }

    public function test_clients_can_register_ten_times_a_minute(): void
    {
        $register = fn () => $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']]);

        foreach (range(1, 10) as $attempt) {
            $register()->assertSuccessful();
        }

        $register()->assertTooManyRequests();
    }

    public function test_the_mcp_servers_preferences_leave_out_the_url_and_their_link_when_the_server_is_off(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('mcp-servers.edit'))->assertInertia(fn (Assert $page) => $page
            ->where('mcpUrl', url('/mcp'))
            ->where('settingsLinks', fn ($links) => collect($links)->contains('url', route('mcp-servers.edit'))));

        config(['services.mcp_server_enabled' => false]);
        $this->actingAs($user)->get(route('mcp-servers.edit'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('mcpUrl', null)
            ->where('settingsLinks', fn ($links) => ! collect($links)->contains('url', route('mcp-servers.edit'))));
    }
}
