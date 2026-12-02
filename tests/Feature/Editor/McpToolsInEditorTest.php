<?php

namespace Tests\Feature\Editor;

use App\Enums\WorkspaceRole;
use App\Models\Credential;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\FakesMcpServers;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class McpToolsInEditorTest extends TestCase
{
    use FakesMcpServers, RefreshDatabase, RunsWorkflows;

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
     * @param  array<string, mixed>  $config
     */
    private function editor(array $config): Testable
    {
        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(
            ['start' => 'core.manual_trigger', 'call' => ['core.mcp_tool', ['server_url' => 'https://mcp.example.com/mcp', ...$config]]],
            ['start->call'],
        )]);
        $user = User::factory()->memberOf($this->workspace, WorkspaceRole::Editor)->create();

        return Livewire::actingAs($user)->test('pages::workflows.edit', ['workspace' => $this->workspace, 'workflow' => $workflow])
            ->call('selectNode', 'call');
    }

    public function test_lists_the_servers_tools_with_the_nodes_authentication(): void
    {
        $this->fakeMcpServer(tools: $this->tools);
        Credential::factory()->for($this->workspace)->create(['id' => $this->settingId('mcp'), 'config' => ['header' => 'Authorization', 'prefix' => 'Bearer', 'token' => 'tok_mcp_123']]);

        $this->editor(['credential' => $this->settingId('mcp')])
            ->call('loadMcpTools')
            ->assertSet('mcpTools.tools.search_invoices.title', 'Search invoices')
            ->assertSet('mcpTools.tools.ping.parameters', [])
            ->assertSee(['Reload tools', 'Choose a tool']);

        $this->assertSame(['Bearer tok_mcp_123'], $this->mcpCalls('tools/list')[0]['request']->header('Authorization'));
    }

    public function test_picking_a_tool_fills_empty_arguments_with_its_required_parameters(): void
    {
        $this->fakeMcpServer(tools: $this->tools);

        $editor = $this->editor([])
            ->call('loadMcpTools')
            ->call('pickMcpTool', 'search_invoices')
            ->assertSet('form.tool', 'search_invoices')
            ->assertSee(['Finds invoices for a customer.', 'The customer name.', 'string | string[]']);

        $this->assertSame(['customer' => '', 'status' => 'open'], json_decode($editor->get('form.arguments'), true));
        $this->assertSame(['customer', 'status', 'limit', 'tags'], array_column($editor->get('mcpTools.tools.search_invoices.parameters'), 'name'));
    }

    public function test_picking_a_tool_keeps_arguments_already_written(): void
    {
        $this->fakeMcpServer(tools: $this->tools);

        $this->editor(['arguments' => '{"customer": "Acme"}'])
            ->call('loadMcpTools')
            ->call('pickMcpTool', 'search_invoices')
            ->assertSet('form.tool', 'search_invoices')
            ->assertSet('form.arguments', '{"customer": "Acme"}');
    }

    public function test_a_tool_the_server_did_not_list_cannot_be_picked(): void
    {
        $this->fakeMcpServer(tools: $this->tools);

        $this->editor(['tool' => 'ping'])
            ->call('loadMcpTools')
            ->call('pickMcpTool', 'drop_tables')
            ->assertSet('form.tool', 'ping');
    }

    public function test_a_url_with_placeholders_is_not_called(): void
    {
        Http::fake();

        $this->editor(['server_url' => 'https://{{ trigger.values.host }}/mcp'])
            ->call('loadMcpTools')
            ->assertSet('mcpTools.error', 'Enter the server URL without placeholders to list its tools.');

        Http::assertNothingSent();
    }

    public function test_says_why_the_tools_could_not_be_listed(): void
    {
        Http::fake(['mcp.example.com/*' => Http::response('', 401)]);

        $this->editor([])
            ->call('loadMcpTools')
            ->assertSet('mcpTools.tools', null)
            ->assertSee('mcp.example.com refused the request.');
    }

    public function test_internal_servers_need_the_workspace_allowlist(): void
    {
        Http::fake();

        $this->editor(['server_url' => 'http://tools.corp.internal/mcp'])
            ->call('loadMcpTools')
            ->assertSee('internal address 10.20.0.9');

        Http::assertNothingSent();
    }
}
