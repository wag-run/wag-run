<?php

namespace Tests\Feature\Api;

use App\Enums\ExecutionStatus;
use App\Enums\WorkspaceRole;
use App\Models\DelegatedAccess;
use App\Models\Execution;
use App\Models\OidcIdentity;
use App\Models\OidcProvider;
use App\Models\Secret;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Services\WorkflowApi;
use App\Services\Workflows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

/**
 * A workflow published as an MCP server through its MCP server trigger.
 */
class WorkflowMcpServerTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    private Workspace $workspace;

    private Workflow $workflow;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerFixtureNodes();
        Sleep::fake(syncWithCarbon: true);
        $this->workspace = Workspace::factory()->create();
    }

    /**
     * Publish a workflow with a "server" MCP server trigger, and return the
     * server's address. Without nodes of its own, get_order ends at "found".
     *
     * @param  array<string, mixed>  $trigger
     * @param  array<string, string|array{0: string, 1?: array<string, mixed>}>|null  $nodes
     * @param  list<string>  $edges
     */
    private function server(array $trigger = [], ?array $nodes = null, array $edges = ['server:tool_1->found']): string
    {
        $this->workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(
            ['server' => ['core.mcp_server_trigger', $this->triggerConfig($trigger)], ...($nodes ?? ['found' => ['emit', ['value' => 'Order {{ trigger.arguments.order_id }}']]])],
            $edges,
        )]);
        app(Workflows::class)->publish($this->workflow);

        return (string) $this->workflow->triggers()->sole()->url();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function triggerConfig(array $overrides = []): array
    {
        return [
            'server_name' => 'support-desk',
            'instructions' => 'Look up the order before refunding it.',
            'access' => 'members',
            'tools' => [
                ['name' => 'get_order', 'description' => 'One order with its items.', 'effect' => 'read', 'arguments' => [
                    ['name' => 'order_id', 'type' => 'string', 'description' => 'The order number', 'required' => true],
                    ['name' => 'limit', 'type' => 'integer', 'required' => false],
                ]],
                ['name' => 'refund_order', 'description' => 'Request a refund.', 'effect' => 'destructive', 'arguments' => [['name' => 'order_id', 'type' => 'string', 'required' => true]]],
            ],
            'resources' => [
                ['name' => 'Refund policy', 'uri' => 'docs://refund-policy', 'mime_type' => 'text/markdown', 'source' => 'text', 'text' => '# Refunds over $25 need approval'],
                ['name' => 'Order', 'uri' => 'orders://{id}', 'mime_type' => 'application/json', 'source' => 'workflow'],
            ],
            'skills' => [['name' => 'handle-refunds', 'description' => 'How to handle a refund request.', 'instructions' => 'Read the refund policy first.']],
            ...$overrides,
        ];
    }

    /**
     * @param  list<string>  $scopes
     */
    private function signInAs(WorkspaceRole $role = WorkspaceRole::Viewer, array $scopes = [WorkflowApi::SCOPE_MCP_SERVERS]): User
    {
        $user = User::factory()->memberOf($this->workspace, $role)->create(['name' => 'Sam Lee']);
        Passport::actingAs($user, $scopes);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, string>  $headers
     */
    private function rpc(string $url, string $method, array $params = [], array $headers = []): TestResponse
    {
        return $this->postJson($url, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params], $headers);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function callTool(string $url, string $name, array $arguments = []): TestResponse
    {
        return $this->rpc($url, 'tools/call', ['name' => $name, 'arguments' => (object) $arguments])->assertOk();
    }

    public function test_a_server_for_members_asks_clients_to_sign_in_for_the_scope_that_only_calls_workflows(): void
    {
        $url = $this->server();
        $key = $this->workflow->triggers()->sole()->key;

        $challenge = $this->rpc($url, 'tools/list')->assertUnauthorized()->headers->get('WWW-Authenticate');

        $this->assertStringContainsString('resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp/s/'.$key).'"', (string) $challenge);
        $this->assertStringContainsString('scope="mcp:servers"', (string) $challenge);
        $this->getJson('/.well-known/oauth-protected-resource/mcp/s/'.$key)
            ->assertOk()
            ->assertJson(['resource' => $url, 'scopes_supported' => ['mcp:servers']]);
    }

    public function test_the_server_offers_what_the_published_trigger_lists_without_starting_a_run(): void
    {
        $url = $this->server();
        $this->signInAs();

        $this->rpc($url, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']])
            ->assertOk()
            ->assertJsonPath('result.serverInfo.name', 'support-desk')
            ->assertJsonPath('result.instructions', 'Look up the order before refunding it.');

        $tools = $this->rpc($url, 'tools/list')->assertOk()->json('result.tools');
        $this->assertSame(['get_order', 'refund_order'], array_column($tools, 'name'));
        $this->assertSame('One order with its items.', $tools[0]['description']);
        $this->assertSame(
            ['type' => 'object', 'properties' => ['order_id' => ['type' => 'string', 'description' => 'The order number'], 'limit' => ['type' => 'integer']], 'required' => ['order_id']],
            $tools[0]['inputSchema'],
        );
        $this->assertSame([true, false], [$tools[0]['annotations']['readOnlyHint'], $tools[0]['annotations']['destructiveHint']]);
        $this->assertSame([false, true], [$tools[1]['annotations']['readOnlyHint'], $tools[1]['annotations']['destructiveHint']]);

        $resources = $this->rpc($url, 'resources/list')->assertOk()->json('result.resources');
        $this->assertSame(['docs://refund-policy', 'skill://handle-refunds/SKILL.md'], array_column($resources, 'uri'));
        $this->rpc($url, 'resources/templates/list')->assertOk()->assertJsonPath('result.resourceTemplates.0.uriTemplate', 'orders://{id}');

        $this->assertSame(0, Execution::count());
    }

    public function test_a_tool_call_runs_down_that_tools_output_as_the_caller_and_answers_with_what_the_path_ends_with(): void
    {
        $url = $this->server();
        $sam = $this->signInAs();

        $result = $this->callTool($url, 'get_order', ['order_id' => 'A-17', 'not_declared' => 'dropped'])->json('result');

        $this->assertFalse($result['isError']);
        $this->assertSame('Order A-17', $result['structuredContent']['value']);

        $run = Execution::sole();
        $this->assertSame(['mcp', 'server', $sam->id], [$run->trigger_type, $run->trigger_node_id, $run->triggered_by]);
        $this->assertSame(
            ['kind' => 'tool', 'name' => 'get_order', 'arguments' => ['order_id' => 'A-17'], 'caller' => ['user_id' => $sam->id, 'name' => 'Sam Lee', 'email' => $sam->email]],
            $run->input,
        );
        $this->assertSame(['server', 'found'], $this->nodesRun($run));
    }

    public function test_a_call_with_missing_or_wrong_arguments_is_refused_and_starts_no_run(): void
    {
        $url = $this->server();
        $this->signInAs();

        $missing = $this->callTool($url, 'get_order')->json('result');
        $wrong = $this->callTool($url, 'get_order', ['order_id' => 'A-17', 'limit' => 'many'])->json('result');

        $this->assertTrue($missing['isError']);
        $this->assertStringContainsString('order id', strtolower($missing['content'][0]['text']));
        $this->assertTrue($wrong['isError']);
        $this->assertStringContainsString('limit', $wrong['content'][0]['text']);
        $this->assertSame(0, Execution::count());
    }

    public function test_a_respond_node_answers_the_call_and_the_run_carries_on(): void
    {
        $url = $this->server(nodes: [
            'reply' => ['core.respond_to_mcp_call', ['content_type' => 'json', 'content' => '{"status": "waiting_for_approval", "order": "{{ trigger.arguments.order_id }}"}']],
            'approve' => 'ask',
        ], edges: ['server:tool_2->reply', 'reply->approve']);
        $this->signInAs();

        $result = $this->callTool($url, 'refund_order', ['order_id' => 'A-17'])->json('result');

        $this->assertSame(['status' => 'waiting_for_approval', 'order' => 'A-17'], $result['structuredContent']);
        $this->assertFalse($result['isError']);
        $run = Execution::sole();
        $this->assertSame(ExecutionStatus::Waiting, $run->status);
        $this->assertSame(['sent' => true], $this->stepFor($run, 'reply')->output);
    }

    public function test_a_respond_node_can_report_an_error_as_text(): void
    {
        $url = $this->server(nodes: [
            'reply' => ['core.respond_to_mcp_call', ['content_type' => 'text', 'content' => 'Order {{ trigger.arguments.order_id }} was already refunded.', 'is_error' => true]],
        ], edges: ['server:tool_2->reply']);
        $this->signInAs();

        $result = $this->callTool($url, 'refund_order', ['order_id' => 'A-17'])->json('result');

        $this->assertTrue($result['isError']);
        $this->assertSame('Order A-17 was already refunded.', $result['content'][0]['text']);
    }

    public function test_a_run_that_fails_is_reported_to_the_caller_as_an_error(): void
    {
        $url = $this->server(nodes: ['found' => ['flaky', ['permanent' => true, 'message' => 'Orders API refused the request (403)']]]);
        $this->signInAs();

        $result = $this->callTool($url, 'get_order', ['order_id' => 'A-17'])->json('result');

        $this->assertTrue($result['isError']);
        $this->assertSame('Orders API refused the request (403)', $result['content'][0]['text']);
    }

    public function test_a_caller_who_is_not_signed_in_is_told_the_run_failed_but_not_why(): void
    {
        $url = $this->server(['access' => 'anyone'], ['found' => ['flaky', ['permanent' => true, 'message' => 'billing-db.corp.internal resolves to the internal address 10.40.2.17']]]);

        $result = $this->callTool($url, 'get_order', ['order_id' => 'A-17'])->json('result');

        $this->assertTrue($result['isError']);
        $this->assertSame('The run ended as Failed.', $result['content'][0]['text']);
    }

    public function test_a_run_still_waiting_tells_the_caller_it_carries_on_instead_of_timing_out(): void
    {
        $url = $this->server(nodes: ['found' => 'ask']);
        $this->signInAs();

        $result = $this->callTool($url, 'get_order', ['order_id' => 'A-17'])->json('result');

        $run = Execution::sole();
        $this->assertFalse($result['isError']);
        $this->assertSame(
            [$run->id, 'waiting', route('workspaces.executions.show', [$this->workspace, $run])],
            [$result['structuredContent']['execution_id'], $result['structuredContent']['status'], $result['structuredContent']['url']],
        );
        $this->assertStringContainsString('still going', $result['structuredContent']['message']);
    }

    public function test_reading_a_resource_the_workflow_answers_starts_a_run_with_the_values_in_its_address(): void
    {
        $url = $this->server(nodes: ['record' => ['emit', ['value' => 'Record {{ trigger.arguments.id }}']]], edges: ['server:resource_2->record']);
        $this->signInAs();

        $contents = $this->rpc($url, 'resources/read', ['uri' => 'orders://10482'])->assertOk()->json('result.contents');

        $this->assertSame(['orders://10482', 'application/json'], [$contents[0]['uri'], $contents[0]['mimeType']]);
        $this->assertSame('Record 10482', json_decode($contents[0]['text'], true)['value']);
        $run = Execution::sole();
        $this->assertSame(['resource', 'Order', ['id' => '10482'], 'orders://10482'], [$run->input['kind'], $run->input['name'], $run->input['arguments'], $run->input['uri']]);
        $this->assertSame(['server', 'record'], $this->nodesRun($run));
    }

    public function test_fixed_text_and_skills_are_read_without_starting_a_run(): void
    {
        $url = $this->server();
        $this->signInAs();

        $this->rpc($url, 'resources/read', ['uri' => 'docs://refund-policy'])->assertOk()
            ->assertJsonPath('result.contents.0.text', '# Refunds over $25 need approval')
            ->assertJsonPath('result.contents.0.mimeType', 'text/markdown');
        $skill = $this->rpc($url, 'resources/read', ['uri' => 'skill://handle-refunds/SKILL.md'])->assertOk()->json('result.contents.0.text');

        $this->assertStringContainsString('name: handle-refunds', $skill);
        $this->assertStringContainsString('Read the refund policy first.', $skill);
        $this->assertSame(0, Execution::count());
    }

    public function test_a_prompt_is_listed_and_filled_in_with_what_the_person_typed_without_starting_a_run(): void
    {
        $url = $this->server(['access' => 'anyone', 'prompts' => [[
            'name' => 'summarize-order',
            'description' => 'Summarize one order for a customer.',
            'arguments' => [['name' => 'order_id', 'description' => 'The order number', 'required' => true], ['name' => 'tone', 'required' => false]],
            'message' => 'Look up order {order_id} and summarize it in a {tone} tone. Leave {other} as it is.',
        ]]]);

        $this->rpc($url, 'prompts/list')->assertOk()
            ->assertJsonPath('result.prompts.0.name', 'summarize-order')
            ->assertJsonPath('result.prompts.0.description', 'Summarize one order for a customer.')
            ->assertJsonPath('result.prompts.0.arguments', [
                ['name' => 'order_id', 'description' => 'The order number', 'required' => true],
                ['name' => 'tone', 'description' => '', 'required' => false],
            ]);

        $this->rpc($url, 'prompts/get', ['name' => 'summarize-order', 'arguments' => ['order_id' => 'A-17', 'tone' => 'friendly']])->assertOk()
            ->assertJsonPath('result.messages.0.role', 'user')
            ->assertJsonPath('result.messages.0.content.text', 'Look up order A-17 and summarize it in a friendly tone. Leave {other} as it is.');

        $missing = $this->rpc($url, 'prompts/get', ['name' => 'summarize-order', 'arguments' => (object) []])->json();
        $this->assertStringContainsString('order id', strtolower(json_encode($missing)));

        $this->assertSame(0, Execution::count());
    }

    public function test_guests_people_outside_the_workspace_and_tokens_without_the_scope_are_refused(): void
    {
        $url = $this->server();

        $this->signInAs(WorkspaceRole::Guest);
        $this->rpc($url, 'tools/list')->assertForbidden();

        Passport::actingAs(User::factory()->memberOf(Workspace::factory()->create(), WorkspaceRole::Admin)->create(), [WorkflowApi::SCOPE_MCP_SERVERS]);
        $this->rpc($url, 'tools/list')->assertForbidden();

        $this->signInAs(WorkspaceRole::Editor, [WorkflowApi::SCOPE_WORKFLOWS_READ]);
        $this->assertStringContainsString('insufficient_scope', (string) $this->rpc($url, 'tools/list')->assertForbidden()->headers->get('WWW-Authenticate'));
    }

    public function test_a_member_deactivated_in_the_organization_is_refused_though_their_token_still_works(): void
    {
        $url = $this->server();
        $user = $this->signInAs();
        // As for a real bearer token, which signs nobody in to the app itself.
        Auth::shouldUse('web');

        $this->rpc($url, 'tools/list')->assertOk();

        $this->workspace->organization->users()->updateExistingPivot($user->id, ['deactivated_at' => now()]);

        $this->rpc($url, 'tools/list')->assertForbidden();
        $this->rpc($url, 'tools/call', ['name' => 'get_order', 'arguments' => ['order_id' => 'A-17']])->assertForbidden();
        $this->assertSame(0, Execution::count());
    }

    public function test_every_tool_is_listed_at_once(): void
    {
        $url = $this->server(['access' => 'anyone', 'tools' => array_map(fn (int $n) => ['name' => "tool_{$n}", 'arguments' => []], range(1, 30))], edges: []);

        $this->rpc($url, 'tools/list')->assertOk()->assertJsonCount(30, 'result.tools')->assertJsonMissingPath('result.nextCursor');
    }

    public function test_a_sign_in_for_workflow_servers_cannot_manage_wag_run_through_the_apps_own_server(): void
    {
        $this->server();
        $this->signInAs(WorkspaceRole::Admin);

        $result = $this->rpc('/mcp', 'tools/call', ['name' => 'list-workspaces', 'arguments' => (object) []])->json('result');

        $this->assertTrue($result['isError']);
    }

    public function test_a_server_that_takes_a_token_checks_it_and_runs_as_nobody(): void
    {
        Secret::factory()->for($this->workspace)->create(['key' => 'desk_token', 'value' => 'tkn-desk-123456']);
        $url = $this->server(['access' => 'token', 'secret' => 'desk_token']);

        $refused = $this->rpc($url, 'tools/list', headers: ['Authorization' => 'Bearer wrong'])->assertUnauthorized();
        $this->assertStringNotContainsString('resource_metadata', (string) $refused->headers->get('WWW-Authenticate'));
        $this->rpc($url, 'tools/list')->assertUnauthorized();

        $result = $this->rpc($url, 'tools/call', ['name' => 'get_order', 'arguments' => ['order_id' => 'A-17']], ['Authorization' => 'Bearer tkn-desk-123456'])->assertOk()->json('result');

        $this->assertSame('Order A-17', $result['structuredContent']['value']);
        $run = Execution::sole();
        $this->assertNull($run->triggered_by);
        $this->assertArrayNotHasKey('caller', $run->input);
    }

    public function test_a_server_for_anyone_needs_only_its_address(): void
    {
        $url = $this->server(['access' => 'anyone']);

        $this->assertSame('Order A-17', $this->callTool($url, 'get_order', ['order_id' => 'A-17'])->json('result.structuredContent.value'));
        $this->rpc(route('mcp.servers.show', 'not-a-real-key'), 'tools/list')->assertNotFound();
    }

    public function test_a_disabled_workflow_and_a_full_house_of_waiting_calls_answer_with_an_error_and_start_nothing(): void
    {
        $url = $this->server(['access' => 'anyone']);

        config(['workflows.webhooks.max_waiting' => 0]);
        $busy = $this->callTool($url, 'get_order', ['order_id' => 'A-17'])->json('result');
        config(['workflows.webhooks.max_waiting' => 8]);
        $this->workflow->forceFill(['is_enabled' => false])->save();
        $disabled = $this->callTool($url, 'get_order', ['order_id' => 'A-17'])->json('result');

        $this->assertSame([true, true], [$busy['isError'], $disabled['isError']]);
        $this->assertStringContainsString('Too many calls are waiting', $busy['content'][0]['text']);
        $this->assertSame(0, Execution::count());
    }

    public function test_publishing_again_keeps_the_address_and_changes_what_the_server_offers(): void
    {
        $url = $this->server(['access' => 'anyone']);

        $this->workflow->update(['draft_graph' => $this->graph(
            ['server' => ['core.mcp_server_trigger', $this->triggerConfig(['access' => 'anyone', 'tools' => [['name' => 'find_order', 'effect' => 'read', 'arguments' => []]]])]],
        )]);
        app(Workflows::class)->publish($this->workflow->refresh());

        $this->assertSame($url, $this->workflow->triggers()->sole()->url());
        $this->assertSame(['find_order'], array_column($this->rpc($url, 'tools/list')->json('result.tools'), 'name'));
    }

    public function test_a_workflow_can_have_one_mcp_server_trigger_and_a_respond_node_needs_it(): void
    {
        $two = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph([
            'one' => ['core.mcp_server_trigger', $this->triggerConfig()],
            'two' => ['core.mcp_server_trigger', $this->triggerConfig(['server_name' => 'second'])],
        ])]);
        $orphan = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(
            ['start' => 'core.manual_trigger', 'reply' => ['core.respond_to_mcp_call', ['content' => '{}']]],
            ['start->reply'],
        )]);

        $problems = fn (Workflow $workflow) => rescue(fn () => app(Workflows::class)->publish($workflow), fn (ValidationException $e) => $e->errors()['graph'], report: false);

        $this->assertSame(['A workflow can have one MCP server trigger. Add its tools, resources, prompts, and skills to that one.'], $problems($two));
        $this->assertSame(['Node "reply" answers an MCP call, but this workflow has no MCP server trigger.'], $problems($orphan));
    }

    public function test_a_server_for_members_of_one_sign_in_provider_lets_in_only_members_who_sign_in_with_it(): void
    {
        $provider = OidcProvider::factory()->for($this->workspace->organization)->create(['name' => 'Contoso ID']);
        DelegatedAccess::factory()->for($provider, 'provider')->create();
        $url = $this->server(['access' => 'oidc:'.$provider->id]);

        $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Claude', ['https://claude.ai/callback'], confidential: false);
        $this->get('/oauth/authorize?'.http_build_query([
            'client_id' => $client->id,
            'redirect_uri' => 'https://claude.ai/callback',
            'response_type' => 'code',
            'scope' => WorkflowApi::SCOPE_MCP_SERVERS,
            'state' => 'xyz',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 64), true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'resource' => $url,
        ]))->assertRedirect(route('oidc.redirect', $provider));

        $sam = $this->signInAs();
        $this->rpc($url, 'tools/list')->assertForbidden()->assertJson(['message' => 'This server is for members who sign in with Contoso ID. Sign out, then sign in with Contoso ID.']);

        OidcIdentity::query()->create(['oidc_provider_id' => $provider->id, 'user_id' => $sam->id, 'subject' => 'sam']);
        $this->rpc($url, 'tools/list')->assertOk();

        $provider->update(['enabled' => false]);
        $this->rpc($url, 'tools/list')->assertForbidden();
    }

    public function test_steps_that_act_as_the_caller_need_a_server_whose_callers_are_people(): void
    {
        $provider = OidcProvider::factory()->for($this->workspace->organization)->create();
        $entry = DelegatedAccess::factory()->for($provider, 'provider')->create(['name' => 'Orders API']);
        $nodes = [
            'refund' => ['core.http_request', ['method' => 'POST', 'url' => 'https://orders.example.com/refund', 'credential' => $entry->reference()]],
        ];
        $problems = fn (array $trigger) => rescue(function () use ($trigger, $nodes) {
            $this->server($trigger, $nodes, ['server:tool_1->refund']);

            return [];
        }, fn (ValidationException $e) => $e->errors()['graph'], report: false);

        $this->assertSame(
            ['refund acts as the caller, but callers of "server" aren\'t people, so it would fail. Choose a sign-in under Who can connect, or give that step a workspace credential.'],
            $problems(['access' => 'anyone']),
        );
        $this->assertSame([], $problems(['access' => 'oidc:'.$provider->id]));
    }

    public function test_a_trigger_with_clashing_or_badly_named_entries_cannot_be_published(): void
    {
        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(['server' => ['core.mcp_server_trigger', [
            'server_name' => 'Support Desk',
            'access' => 'members',
            'tools' => [['name' => 'get_order', 'arguments' => []], ['name' => 'get_order', 'arguments' => [['name' => 'order id']]], ['name' => 'refund_order', 'arguments' => [['name' => 'order.id']]]],
            'resources' => [['name' => 'Policy', 'uri' => 'refund-policy', 'source' => 'text', 'text' => 'x'], ['name' => 'Order', 'uri' => 'orders://open'], ['name' => 'Order', 'uri' => 'orders://closed']],
            'prompts' => [['name' => 'summarize', 'message' => ''], ['name' => 'draft', 'message' => 'x', 'arguments' => [['name' => 'order-id']]]],
            'skills' => [['name' => 'Handle Refunds', 'description' => 'x', 'instructions' => 'y']],
        ]]])]);

        $problems = rescue(fn () => app(Workflows::class)->publish($workflow), fn (ValidationException $e) => implode("\n", $e->errors()['graph']), report: false);

        foreach (['its server name must be lowercase', 'two of its tools are called "get_order"', 'the arguments of the tool "get_order"', 'the arguments of the tool "refund_order"', 'the resource "Policy" needs a name and an address', 'two of its resources are called "Order"', 'prompt 1 needs a name', 'the arguments of the prompt "draft"', 'skill 1 needs a name'] as $expected) {
            $this->assertStringContainsString($expected, $problems);
        }
    }
}
