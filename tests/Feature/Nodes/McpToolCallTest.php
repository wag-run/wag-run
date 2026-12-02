<?php

namespace Tests\Feature\Nodes;

use App\Enums\ExecutionStatus;
use App\Enums\StepStatus;
use App\Models\Credential;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Support\RunChain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakesMcpServers;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class McpToolCallTest extends TestCase
{
    use FakesMcpServers, RefreshDatabase, RunsWorkflows;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->resolveHosts();
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  list<string>  $edges
     * @param  array<string, mixed>  $extraNodes
     * @param  array<string, int>|null  $retry
     */
    private function mcpWorkflow(array $config, ?Workspace $workspace = null, array $edges = ['start->call'], array $extraNodes = [], ?array $retry = null): Workflow
    {
        return $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'call' => ['core.mcp_tool', ['server_url' => 'https://mcp.example.com/mcp', ...$config], $retry], ...$extraNodes],
            $edges,
        ), $workspace);
    }

    public function test_calls_the_tool_with_templated_arguments_and_the_settings_authentication(): void
    {
        $this->fakeMcpServer(call: fn (string $tool, array $arguments) => [
            'content' => [['type' => 'text', 'text' => "Found 2 invoices for {$arguments['customer']}"]],
            'structuredContent' => ['count' => 2],
        ]);
        $workspace = Workspace::factory()->create();
        Credential::factory()->for($workspace)->create(['id' => $this->settingId('mcp'), 'config' => ['header' => 'Authorization', 'prefix' => 'Bearer', 'token' => 'tok_mcp_123']]);

        $execution = $this->runWorkflow($this->mcpWorkflow([
            'credential' => $this->settingId('mcp'),
            'tool' => 'search_invoices',
            'arguments' => '{"customer": "{{ trigger.values.customer }}", "limit": {{ trigger.values.limit }}}',
        ], $workspace), ['values' => ['customer' => 'Acme', 'limit' => 5]]);

        $this->assertSame(ExecutionStatus::Complete, $execution->status);
        $this->assertSame(['search_invoices'], array_column(array_column($this->mcpCalls(), 'params'), 'name'));
        $this->assertSame(['customer' => 'Acme', 'limit' => 5], $this->mcpCalls()[0]['params']['arguments']);
        $this->assertSame([], array_filter($this->mcpMessages, fn (array $message) => $message['request']->header('Authorization') !== ['Bearer tok_mcp_123']));

        $output = $this->stepFor($execution, 'call')->output;
        $this->assertSame('Found 2 invoices for Acme', $output['text']);
        $this->assertSame(['count' => 2], $output['data']);
        $this->assertFalse($output['is_error']);
    }

    public function test_a_tool_error_fails_the_step_without_retrying_and_the_error_output_receives_the_answer(): void
    {
        $this->fakeMcpServer(call: fn () => ['content' => [['type' => 'text', 'text' => 'Customer not found']], 'isError' => true]);

        $execution = $this->runWorkflow($this->mcpWorkflow(['tool' => 'search_invoices'], extraNodes: ['handle' => 'core.compose'], edges: ['start->call', 'call:error->handle'], retry: ['max_retries' => 2, 'backoff_seconds' => 0]));

        $this->assertSame(StepStatus::Failed, $this->stepFor($execution, 'call')->status);
        $this->assertSame('The tool search_invoices reported an error: Customer not found', $this->stepFor($execution, 'call')->error['message']);
        $this->assertSame(1, $execution->steps()->where('node_id', 'call')->count());
        $this->assertContains('handle', $this->nodesRun($execution));
    }

    public function test_a_tool_error_can_be_the_output_instead(): void
    {
        $this->fakeMcpServer(call: fn () => ['content' => [['type' => 'text', 'text' => 'Customer not found']], 'isError' => true]);

        $execution = $this->runWorkflow($this->mcpWorkflow(['tool' => 'search_invoices', 'fail_on_tool_error' => false]));

        $this->assertSame(ExecutionStatus::Complete, $execution->status);
        $this->assertTrue($this->stepFor($execution, 'call')->output['is_error']);
        $this->assertSame('Customer not found', $this->stepFor($execution, 'call')->output['text']);
    }

    public function test_images_come_back_as_files(): void
    {
        Storage::fake('local');
        $this->fakeMcpServer(call: fn () => ['content' => [
            ['type' => 'text', 'text' => 'Here is the chart'],
            ['type' => 'image', 'data' => base64_encode('png-bytes'), 'mimeType' => 'image/png'],
        ]]);

        $execution = $this->runWorkflow($this->mcpWorkflow(['tool' => 'chart']));

        $output = $this->stepFor($execution, 'call')->output;
        $this->assertSame(ExecutionStatus::Complete, $execution->status);
        $this->assertCount(1, $output['files']);
        $this->assertSame('image-2.png', $output['files'][0]['name']);
        $this->assertSame('image/png', $output['files'][0]['mime']);
        $this->assertArrayNotHasKey('data', $output['content'][1]);
        $this->assertSame($output['files'][0], $output['content'][1]['file']);
    }

    public function test_a_server_that_refuses_the_credentials_fails_without_retrying(): void
    {
        Http::fake(['mcp.example.com/*' => Http::response(['error' => 'invalid_token'], 401, ['WWW-Authenticate' => 'Bearer error="invalid_token"'])]);

        $execution = $this->runWorkflow($this->mcpWorkflow(['tool' => 'search_invoices'], retry: ['max_retries' => 2, 'backoff_seconds' => 0]));

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertSame('mcp.example.com refused the request. Check the authentication setting, or choose one if the server needs it.', $execution->error['message']);
        $this->assertSame(1, $execution->steps()->where('node_id', 'call')->count());
    }

    public function test_an_error_from_the_server_fails_the_step_with_its_message(): void
    {
        $this->fakeMcpServer(call: fn () => ['error' => ['code' => -32602, 'message' => 'Unknown tool: search']]);

        $execution = $this->runWorkflow($this->mcpWorkflow(['tool' => 'search']));

        $this->assertSame('The MCP server returned an error: Unknown tool: search', $execution->error['message']);
    }

    public function test_arguments_must_be_a_json_object(): void
    {
        $this->fakeMcpServer();

        $execution = $this->runWorkflow($this->mcpWorkflow(['tool' => 'search', 'arguments' => '["Acme"]']));

        $this->assertSame('The arguments must be a JSON object, such as {"query": "invoices"}.', $execution->error['message']);
        Http::assertNothingSent();
    }

    public function test_a_server_that_cannot_be_reached_is_retried(): void
    {
        $attempts = 0;
        Http::fake(['mcp.example.com/*' => function () use (&$attempts) {
            $attempts++;

            return Http::response('Bad gateway', 502);
        }]);

        $execution = $this->runWorkflow($this->mcpWorkflow(['tool' => 'search'], retry: ['max_retries' => 1, 'backoff_seconds' => 0]));

        $this->assertSame(2, $execution->steps()->where('node_id', 'call')->count());
        $this->assertSame(2, $attempts);
    }

    public function test_blocks_internal_addresses_that_are_not_allowlisted(): void
    {
        $this->fakeMcpServer('tools.corp.internal');

        $execution = $this->runWorkflow($this->mcpWorkflow(['server_url' => 'http://tools.corp.internal/mcp', 'tool' => 'search']));

        Http::assertNothingSent();
        $this->assertStringContainsString('internal address 10.20.0.9', $execution->error['message']);
    }

    public function test_connects_through_curl_to_the_address_it_checked(): void
    {
        $this->fakeMcpServer(call: fn () => ['content' => []]);

        $this->runWorkflow($this->mcpWorkflow(['tool' => 'search']));

        $this->assertNotEmpty($this->mcpMessages);

        foreach ($this->mcpMessages as $message) {
            $this->assertFalse($message['options']['stream'], 'PHP\'s stream handler cannot pin the connection.');
            $this->assertSame(['mcp.example.com:443:93.184.215.20'], $message['options']['curl'][CURLOPT_RESOLVE]);
        }
    }

    public function test_allows_internal_hosts_on_the_workspace_allowlist(): void
    {
        $this->fakeMcpServer('tools.corp.internal', call: fn () => ['content' => [['type' => 'text', 'text' => 'ok']]]);
        $workspace = Workspace::factory()->create(['internal_allowlist' => ['*.corp.internal']]);

        $execution = $this->runWorkflow($this->mcpWorkflow(['server_url' => 'http://tools.corp.internal/mcp', 'tool' => 'search'], $workspace));

        $this->assertSame(ExecutionStatus::Complete, $execution->status);
    }

    public function test_calls_to_this_install_name_the_run_making_them(): void
    {
        config(['app.url' => 'https://wag.example.com']);
        $this->fakeMcpServer('wag.example.com');

        $execution = $this->runWorkflow($this->mcpWorkflow(['server_url' => 'https://wag.example.com/mcp', 'tool' => 'list-workspaces']));

        $this->assertNotEmpty($this->mcpMessages);
        Http::assertSent(fn (Request $request) => $request->header(RunChain::HEADER) === [RunChain::headerFor($execution)]);
    }
}
