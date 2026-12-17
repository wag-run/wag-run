<?php

namespace Tests\Feature\Editor;

use App\Enums\WorkspaceRole;
use App\Models\Credential;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\EditsWorkflows;
use Tests\Concerns\FakesMcpServers;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class McpToolsInEditorTest extends TestCase
{
    use EditsWorkflows, FakesMcpServers, RefreshDatabase, RunsWorkflows;

    private Workspace $workspace;

    /**
     * @var list<array<string, mixed>>
     */
    private array $tools = [
        [
            'name' => 'search_invoices',
            'title' => 'Search invoices',
            'description' => 'Finds invoices for a customer.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'limit' => ['type' => 'integer', 'description' => 'At most this many.'],
                    'customer' => ['type' => 'string', 'description' => 'The customer name.'],
                    'status' => ['type' => 'string', 'enum' => ['open', 'paid']],
                    'tags' => ['anyOf' => [['type' => 'string'], ['type' => 'array', 'items' => ['type' => 'string']]]],
                ],
                'required' => ['customer', 'status'],
            ],
        ],
        ['name' => 'ping', 'inputSchema' => ['type' => 'object']],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->resolveHosts();
        $this->workspace = Workspace::factory()->create();
    }

    /**
     * Open the editor on an MCP tool node with these settings, and list the
     * server's tools, as the "Load tools" button does.
     *
     * @param  array<string, mixed>  $config
     * @return array{Workflow, TestResponse}
     */
    private function loadTools(array $config): array
    {
        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(
            ['start' => 'core.manual_trigger', 'call' => ['core.mcp_tool', ['server_url' => 'https://mcp.example.com/mcp', ...$config]]],
            ['start->call'],
        )]);
        $user = User::factory()->memberOf($this->workspace, WorkspaceRole::Editor)->create();

        $this->openEditor($user, $workflow, 'call')->assertOk();

        $response = $this->post($this->editorRoute('nodes.mcp-tools', $workflow, ['node' => 'call']))
            ->assertRedirect($this->editorUrl($workflow, 'call'))
            ->assertInertiaFlash('mcpTools.node', 'call');

        return [$workflow, $response];
    }

    /**
     * The tools listed, as the page receives them.
     *
     * @return array<string, mixed>|null
     */
    private function listedTools(): ?array
    {
        $tools = $this->flashed('mcpTools.tools');

        return $tools === null ? null : json_decode(json_encode($tools), true);
    }

    public function test_lists_the_servers_tools_with_the_nodes_authentication(): void
    {
        $this->fakeMcpServer(tools: $this->tools);
        Credential::factory()->for($this->workspace)->create(['id' => $this->settingId('mcp'), 'config' => ['header' => 'Authorization', 'prefix' => 'Bearer', 'token' => 'tok_mcp_123']]);

        $this->loadTools(['credential' => $this->settingId('mcp')]);

        $this->assertSame('Search invoices', $this->listedTools()['search_invoices']['title']);
        $this->assertSame([], $this->listedTools()['ping']['parameters']);
        $this->assertNull($this->flashed('mcpTools.error'));
        $this->assertSame(['Bearer tok_mcp_123'], $this->mcpCalls('tools/list')[0]['request']->header('Authorization'));
    }

    public function test_a_listed_tool_describes_its_parameters_and_an_example_of_its_required_ones_and_picking_it_saves_it(): void
    {
        $this->fakeMcpServer(tools: $this->tools);

        [$workflow] = $this->loadTools([]);
        $tool = $this->listedTools()['search_invoices'];

        $this->assertSame('Finds invoices for a customer.', $tool['description']);
        $this->assertSame(['customer', 'status', 'limit', 'tags'], array_column($tool['parameters'], 'name'));
        $this->assertSame('The customer name.', $tool['parameters'][0]['description']);
        $this->assertSame('string | string[]', $tool['parameters'][3]['type']);
        $this->assertSame(['customer' => '', 'status' => 'open'], json_decode($tool['example'], true));

        $this->updateNode($workflow, 'call', ['form' => ['tool' => 'search_invoices', 'arguments' => $tool['example']]])->assertSessionHasNoErrors();

        $config = $workflow->fresh()->draft()->node('call')->config;
        $this->assertSame('search_invoices', $config['tool']);
        $this->assertSame(['customer' => '', 'status' => 'open'], json_decode($config['arguments'], true));
    }

    public function test_a_url_with_placeholders_is_not_called(): void
    {
        Http::fake();

        $this->loadTools(['server_url' => 'https://{{ trigger.values.host }}/mcp'])[1]
            ->assertInertiaFlash('mcpTools.error', 'Enter the server URL without placeholders to list its tools.');

        Http::assertNothingSent();
    }

    public function test_says_why_the_tools_could_not_be_listed(): void
    {
        Http::fake(['mcp.example.com/*' => Http::response('', 401)]);

        $this->loadTools([]);

        $this->assertNull($this->listedTools());
        $this->assertStringContainsString('mcp.example.com refused the request.', $this->flashed('mcpTools.error'));
    }

    public function test_internal_servers_need_the_workspace_allowlist(): void
    {
        Http::fake();

        $this->loadTools(['server_url' => 'http://tools.corp.internal/mcp']);

        $this->assertStringContainsString('internal address 10.20.0.9', $this->flashed('mcpTools.error'));
        Http::assertNothingSent();
    }
}
