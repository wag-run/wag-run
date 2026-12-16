<?php

namespace Tests\Feature\Integrations;

use App\Enums\WorkspaceRole;
use App\Models\Credential;
use App\Models\User;
use App\Models\Workspace;
use App\Support\HostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

/**
 * Connecting OAuth settings, with the generic OAuth 2.0 type. The GitHub
 * and Google types, with their install-wide apps, are tested in their
 * package.
 */
class OAuthConnectionsTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    private Workspace $workspace;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->workspace = Workspace::factory()->create();
        $this->admin = User::factory()->memberOf($this->workspace, WorkspaceRole::Admin)->create();

        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return in_array($host, ['auth.example.com', 'api.example.com'], true) ? ['93.184.215.14'] : parent::resolve($host);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function provider(array $config = []): Credential
    {
        return Credential::factory()->for($this->workspace)->create(['id' => $this->settingId('provider'), 'description' => 'provider', 'type' => 'oauth2', 'config' => [
            'authorize_url' => 'https://auth.example.com/authorize', 'token_url' => 'https://auth.example.com/token', 'client_id' => 'client', 'client_secret' => 'secret', 'scope' => 'read write',
            ...$config,
        ]]);
    }

    /**
     * @return array<string, string>
     */
    private function connect(Credential $credential): array
    {
        $location = $this->actingAs($this->admin)
            ->get(route('workspaces.credentials.connect', [$this->workspace, $credential]))
            ->assertRedirect()
            ->headers->get('Location');

        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return ['url' => strtok($location, '?'), ...$query];
    }

    public function test_connecting_sends_the_person_to_the_provider_and_keeps_the_token_it_returns(): void
    {
        $credential = $this->provider();

        $query = $this->connect($credential);

        $this->assertSame('https://auth.example.com/authorize', $query['url']);
        $this->assertSame(['client', 'read write', 'S256'], [$query['client_id'], $query['scope'], $query['code_challenge_method']]);
        $this->assertSame(route('integrations.oauth.callback', 'oauth2'), $query['redirect_uri']);

        Http::fake(['auth.example.com/token' => Http::response(['access_token' => 'new-token', 'refresh_token' => 'refresh', 'expires_in' => 3600])]);

        $this->get(route('integrations.oauth.callback', ['type' => 'oauth2', 'state' => $query['state'], 'code' => 'abc']))
            ->assertRedirect(route('workspaces.credentials', $this->workspace));

        Http::assertSent(fn (Request $request) => $request->url() === 'https://auth.example.com/token' && $request['code'] === 'abc' && filled($request['code_verifier']));
        $config = $credential->refresh()->config;
        $this->assertSame(['new-token', 'refresh'], [$config['access_token'], $config['refresh_token']]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'credential.connected']);
    }

    public function test_a_callback_from_another_attempt_or_a_declined_consent_is_refused(): void
    {
        $credential = $this->provider();

        $this->actingAs($this->admin)->get(route('integrations.oauth.callback', ['type' => 'oauth2', 'state' => 'forged', 'code' => 'abc']))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('oauth_error');

        $query = $this->connect($credential);
        $this->get(route('integrations.oauth.callback', ['type' => 'oauth2', 'state' => $query['state'], 'error' => 'access_denied']))
            ->assertRedirect(route('workspaces.credentials', $this->workspace))
            ->assertSessionHas('oauth_error', 'The provider didn\'t allow the connection: access_denied');

        $this->get(route('integrations.oauth.callback', ['type' => 'oauth2', 'state' => $query['state'], 'code' => 'abc']))
            ->assertSessionHas('oauth_error', 'This connection attempt expired or was started by someone else. Try connecting again.');

        Http::fake(['auth.example.com/token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'The code passed is incorrect or expired.'])]);
        $this->get(route('integrations.oauth.callback', ['type' => 'oauth2', 'state' => $this->connect($credential)['state'], 'code' => 'stale']))
            ->assertSessionHas('oauth_error', 'The provider refused the token request: The code passed is incorrect or expired.');
        $this->assertArrayNotHasKey('access_token', $credential->refresh()->config);
    }

    public function test_editors_cannot_connect_settings(): void
    {
        $editor = User::factory()->memberOf($this->workspace, WorkspaceRole::Editor)->create();

        $this->actingAs($editor)->get(route('workspaces.credentials.connect', [$this->workspace, $this->provider()]))->assertForbidden();
    }

    public function test_editing_a_connected_setting_keeps_its_connection(): void
    {
        $credential = $this->provider(['access_token' => 'kept-token']);

        $editConfig = null;
        $this->actingAs($this->admin)
            ->get(route('workspaces.credentials', $this->workspace))
            ->assertInertia(function (Assert $page) use (&$editConfig) {
                $editConfig = $page->toArray()['props']['credentials'][0]['editConfig'];
            });

        $this->from(route('workspaces.credentials', $this->workspace))
            ->put(route('workspaces.credentials.update', [$this->workspace, $credential->id]), ['type' => 'oauth2', 'description' => 'Renamed', 'config' => $editConfig])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('workspaces.credentials', $this->workspace));

        $this->assertSame('kept-token', $credential->refresh()->config['access_token']);
        $this->assertSame('Renamed', $credential->description);
    }

    public function test_http_calls_refresh_an_expired_token_and_keep_the_refresh_token(): void
    {
        $this->provider(['access_token' => 'old', 'refresh_token' => 'refresh', 'expires_at' => now()->subMinute()->getTimestamp()]);
        Http::fake([
            'auth.example.com/token' => Http::response(['access_token' => 'new', 'expires_in' => 3599]),
            'api.example.com/*' => Http::response(['ok' => true]),
        ]);

        $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'call' => ['core.http_request', ['method' => 'GET', 'url' => 'https://api.example.com/things', 'credential' => $this->settingId('provider')]]],
            ['start->call'],
        ), $this->workspace));

        Http::assertSent(fn (Request $request) => $request->url() === 'https://auth.example.com/token' && $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'refresh');
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'api.example.com') && $request->header('Authorization') === ['Bearer new']);
        $config = Credential::firstWhere('description', 'provider')->config;
        $this->assertSame('refresh', $config['refresh_token']);
        $this->assertGreaterThan(now()->getTimestamp() + 3000, $config['expires_at']);
    }

    public function test_a_provider_cannot_send_its_token_request_to_an_internal_address(): void
    {
        $credential = $this->provider(['token_url' => 'http://127.0.0.1/token']);

        $query = $this->connect($credential);

        $this->get(route('integrations.oauth.callback', ['type' => 'oauth2', 'state' => $query['state'], 'code' => 'abc']))
            ->assertSessionHas('oauth_error', fn (string $error) => str_contains($error, 'internal'));
        Http::assertNothingSent();
    }
}
