<?php

namespace Tests\Concerns;

use App\Support\HostResolver;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A fake remote MCP server that speaks the streamable HTTP transport with
 * the initialize handshake, as most servers do today.
 */
trait FakesMcpServers
{
    /**
     * Every JSON-RPC message the fake servers received, in order.
     *
     * @var list<array{method: string, params: array<string, mixed>, request: Request, options: array<string, mixed>}>
     */
    protected array $mcpMessages = [];

    /**
     * Resolve the test hosts to fixed addresses, so the network guard
     * never looks them up.
     *
     * @param  array<string, list<string>>  $answers
     */
    protected function resolveHosts(array $answers = []): void
    {
        $this->app->instance(HostResolver::class, new class([...['mcp.example.com' => ['93.184.215.20'], 'tools.corp.internal' => ['10.20.0.9']], ...$answers]) extends HostResolver
        {
            /**
             * @param  array<string, list<string>>  $answers
             */
            public function __construct(public array $answers) {}

            public function resolve(string $host): array
            {
                return $this->answers[$host] ?? ['93.184.215.99'];
            }
        });
    }

    /**
     * Answer MCP requests to $host. $call answers tools/call with a
     * CallToolResult, or a JSON-RPC error as ['error' => [...]].
     *
     * @param  list<array<string, mixed>>  $tools  what tools/list returns
     * @param  (Closure(string, array<string, mixed>): array<string, mixed>)|null  $call  given the tool's name and arguments
     */
    protected function fakeMcpServer(string $host = 'mcp.example.com', array $tools = [], ?Closure $call = null): void
    {
        Http::fake([$host.'/*' => function (Request $request, array $options) use ($tools, $call) {
            if ($request->method() === 'DELETE') {
                return Http::response('', 200);
            }

            $message = json_decode($request->body(), true);
            $this->mcpMessages[] = ['method' => (string) $message['method'], 'params' => (array) ($message['params'] ?? []), 'request' => $request, 'options' => $options];

            if (! isset($message['id'])) {
                return Http::response('', 202);
            }

            $result = match ($message['method']) {
                'initialize' => ['protocolVersion' => '2025-11-25', 'capabilities' => ['tools' => (object) []], 'serverInfo' => ['name' => 'Fake', 'version' => '1.0.0']],
                'tools/list' => ['tools' => $tools],
                'tools/call' => $call ? $call((string) $message['params']['name'], (array) ($message['params']['arguments'] ?? [])) : ['content' => []],
                default => ['error' => ['code' => -32601, 'message' => 'Method not found']],
            };

            $body = isset($result['error'])
                ? ['jsonrpc' => '2.0', 'id' => $message['id'], 'error' => $result['error']]
                : ['jsonrpc' => '2.0', 'id' => $message['id'], 'result' => $result];

            return Http::response($body, 200, ['Content-Type' => 'application/json', 'MCP-Session-Id' => 'session-1']);
        }]);
    }

    /**
     * @return list<array{method: string, params: array<string, mixed>, request: Request, options: array<string, mixed>}>
     */
    protected function mcpCalls(string $method = 'tools/call'): array
    {
        return array_values(array_filter($this->mcpMessages, fn (array $message) => $message['method'] === $method));
    }
}
