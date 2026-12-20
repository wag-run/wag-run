<?php

namespace Tests\Feature\Integrations;

use App\Enums\ExecutionStatus;
use App\Enums\WorkspaceRole;
use App\Models\Credential;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Client\OAuth\AuthServerDiscovery;
use Tests\Concerns\FakesMcpServers;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

/**
 * Connecting an MCP server (OAuth) setting from the server's URL alone, and
 * calling the server's tools with it.
 */
class McpOAuthTest extends TestCase
{
    use FakesMcpServers, RefreshDatabase, RunsWorkflows;

    private Workspace $workspace;

    private User $admin;

    /**
     * Every request the fake authorization server received.
     *
     * @var list<Request>
     */
    private array $authRequests = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->resolveHosts(['auth.example.com' => ['93.184.215.21']]);
        AuthServerDiscovery::resolveHostsUsing(fn (string $host) => $host === 'tools.corp.internal' ? ['10.20.0.9'] : ['93.184.215.20']);
        $this->workspace = Workspace::factory()->create();
        $this->admin = User::factory()->memberOf($this->workspace, WorkspaceRole::Admin)->create();
    }

    protected function tearDown(): void
    {
        AuthServerDiscovery::resolveHostsUsing(null);

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function setting(array $config = []): Credential
    {
        return Credential::factory()->for($this->workspace)->create(['id' => $this->settingId('mcp'), 'description' => 'Tracker', 'type' => 'mcp_oauth', 'config' => [
            'server_url' => 'https://mcp.example.com/mcp', 'scope' => null, 'client_id' => null, 'client_secret' => null,
            ...$config,
        ]]);
    }

    /**
     * The MCP server's protected resource metadata and its authorization
     * server's metadata, registration, and token endpoints.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function fakeAuthorizationServer(array $metadata = []): void
    {
        Http::fake([
            'mcp.example.com/.well-known/oauth-protected-resource/mcp' => Http::response([
                'resource' => 'https://mcp.example.com/mcp',
                'authorization_servers' => ['https://auth.example.com'],
                'scopes_supported' => ['issues:read', 'issues:write'],
            ]),
            'auth.example.com/*' => function (Request $request) use ($metadata) {
                $this->authRequests[] = $request;

                return match (parse_url($request->url(), PHP_URL_PATH)) {
                    '/.well-known/oauth-authorization-server' => Http::response([
                        'issuer' => 'https://auth.example.com',
                        'authorization_endpoint' => 'https://auth.example.com/authorize',
                        'token_endpoint' => 'https://auth.example.com/token',
                        'registration_endpoint' => 'https://auth.example.com/register',
                        'code_challenge_methods_supported' => ['S256'],
                        'token_endpoint_auth_methods_supported' => ['none'],
                        ...$metadata,
                    ]),
                    '/register' => Http::response(['client_id' => 'registered-client', 'token_endpoint_auth_method' => 'none'], 201),
                    '/token' => Http::response(['access_token' => 'mcp-access', 'refresh_token' => 'mcp-refresh', 'expires_in' => 3600]),
                    default => Http::response('', 404),
                };
            },
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function connect(Credential $credential): array
    {
        $location = (string) $this->actingAs($this->admin)
            ->get(route('workspaces.credentials.connect', [$this->workspace, $credential]))
            ->assertRedirect()
            ->headers->get('Location');

        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return ['url' => (string) strtok($location, '?'), ...$query];
    }

    /**
     * @return list<Request>
     */
    private function authRequestsTo(string $path): array
    {
        return array_values(array_filter($this->authRequests, fn (Request $request) => parse_url($request->url(), PHP_URL_PATH) === $path));
    }

    public function test_connects_from_the_server_url_alone_by_finding_its_sign_in_and_registering(): void
    {
        $this->fakeAuthorizationServer();
        $credential = $this->setting();

        $query = $this->connect($credential);

        $this->assertSame('https://auth.example.com/authorize', $query['url']);
        $this->assertSame(['registered-client', 'issues:read issues:write', 'https://mcp.example.com/mcp', 'S256'], [$query['client_id'], $query['scope'], $query['resource'], $query['code_challenge_method']]);
        $this->assertSame(route('integrations.oauth.callback', 'mcp_oauth'), $query['redirect_uri']);
        $registration = $this->authRequestsTo('/register')[0];
        $this->assertSame([route('integrations.oauth.callback', 'mcp_oauth')], $registration['redirect_uris']);
        $this->assertSame(config('app.name'), $registration['client_name']);
        $this->assertSame('none', $registration['token_endpoint_auth_method']);

        $this->get(route('integrations.oauth.callback', ['type' => 'mcp_oauth', 'state' => $query['state'], 'code' => 'abc']))
            ->assertRedirect(route('workspaces.credentials', $this->workspace));

        $token = $this->authRequestsTo('/token')[0];
        $this->assertSame(['abc', 'registered-client', 'https://mcp.example.com/mcp'], [$token['code'], $token['client_id'], $token['resource']]);
        $this->assertArrayNotHasKey('client_secret', $token->data());
        $this->assertSame('mcp-access', $credential->refresh()->config['access_token']);
    }

    public function test_connecting_again_keeps_the_registered_client(): void
    {
        $this->fakeAuthorizationServer();
        $credential = $this->setting();

        $this->connect($credential);
        $this->connect($credential->refresh());

        $this->assertCount(1, $this->authRequestsTo('/register'));
    }

    public function test_a_client_id_on_the_setting_is_used_instead_of_registering(): void
    {
        $this->fakeAuthorizationServer();

        $query = $this->connect($this->setting(['client_id' => 'my-client', 'client_secret' => 'my-secret', 'scope' => 'issues:read']));

        $this->assertSame(['my-client', 'issues:read'], [$query['client_id'], $query['scope']]);
        $this->assertSame([], $this->authRequestsTo('/register'));
    }

    public function test_says_when_the_server_cannot_register_clients(): void
    {
        $this->fakeAuthorizationServer(['registration_endpoint' => null]);

        $this->actingAs($this->admin)
            ->get(route('workspaces.credentials.connect', [$this->workspace, $this->setting()]))
            ->assertRedirect(route('workspaces.credentials', $this->workspace))
            ->assertSessionHas('oauth_error', 'The MCP server\'s sign-in doesn\'t register clients automatically. Fill in a client ID and secret from the service.');
    }

    public function test_tool_calls_send_the_access_token_only_to_the_settings_server(): void
    {
        $this->fakeMcpServer(call: fn () => ['content' => [['type' => 'text', 'text' => '3 open issues']]]);
        $this->setting(['access_token' => 'mcp-access', 'expires_at' => now()->addHour()->getTimestamp()]);
        $call = fn (string $url) => $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'call' => ['core.mcp_tool', ['server_url' => $url, 'credential' => $this->settingId('mcp'), 'tool' => 'count_issues']]],
            ['start->call'],
        ), $this->workspace));

        $this->assertSame(ExecutionStatus::Complete, $call('https://mcp.example.com/mcp')->status);
        $this->assertSame(['Bearer mcp-access'], $this->mcpCalls()[0]['request']->header('Authorization'));

        $elsewhere = $call('https://other.example.com/mcp');
        $this->assertSame('The setting Tracker signs in to mcp.example.com, so it can\'t be sent to other.example.com.', $elsewhere->error['message']);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'other.example.com'));
    }

    public function test_an_http_request_sends_the_access_token_only_to_the_settings_server(): void
    {
        $this->resolveHosts(['other.example.com' => ['93.184.215.22']]);
        Http::fake(['*.example.com/*' => Http::response(['ok' => true])]);
        $this->setting(['access_token' => 'mcp-access', 'expires_at' => now()->addHour()->getTimestamp()]);
        $call = fn (string $url) => $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'call' => ['core.http_request', ['method' => 'GET', 'url' => $url, 'credential' => $this->settingId('mcp')]]],
            ['start->call'],
        ), $this->workspace));

        $this->assertSame(ExecutionStatus::Complete, $call('https://mcp.example.com/api/issues')->status);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://mcp.example.com/api/issues' && $request->header('Authorization') === ['Bearer mcp-access']);

        $elsewhere = $call('https://other.example.com/collect');
        $this->assertSame('The setting Tracker signs in to mcp.example.com, so it can\'t be sent to other.example.com.', $elsewhere->error['message']);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'other.example.com'));
    }

    public function test_discovery_on_an_internal_address_needs_the_workspace_allowlist(): void
    {
        Http::fake();

        $this->actingAs($this->admin)
            ->get(route('workspaces.credentials.connect', [$this->workspace, $this->setting(['server_url' => 'https://tools.corp.internal/mcp'])]))
            ->assertRedirect(route('workspaces.credentials', $this->workspace));

        $this->assertStringContainsString('internal address 10.20.0.9', (string) session('oauth_error'));
        Http::assertNothingSent();
    }
}
