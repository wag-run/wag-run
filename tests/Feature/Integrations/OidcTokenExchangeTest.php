<?php

namespace Tests\Feature\Integrations;

use App\Engine\Engine;
use App\Enums\ExecutionStatus;
use App\Enums\WorkspaceRole;
use App\Models\Credential;
use App\Models\Execution;
use App\Models\OidcIdentity;
use App\Models\OidcProvider;
use App\Models\User;
use App\Models\Workspace;
use App\Services\OidcSignIn;
use App\Support\HostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

/**
 * Company sign-in credentials: the organization's sign-in provider swaps
 * the sign-in of the person who started a run for a token to another service.
 */
class OidcTokenExchangeTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    private const ISSUER = 'https://id.example.com';

    private Workspace $workspace;

    private OidcProvider $provider;

    private User $sam;

    /**
     * What the fake provider's token endpoint answers, by grant type.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $grants = [
        'refresh_token' => ['access_token' => 'sam-sign-in-token', 'expires_in' => 300],
        'urn:ietf:params:oauth:grant-type:token-exchange' => ['access_token' => 'sam-orders-token', 'expires_in' => 600],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->workspace = Workspace::factory()->create();
        $this->provider = OidcProvider::factory()->for($this->workspace->organization)->create(['name' => 'Acme ID', 'issuer' => self::ISSUER, 'client_id' => 'wag-run']);
        $this->sam = User::factory()->memberOf($this->workspace, WorkspaceRole::Viewer)->create(['name' => 'Sam Lee']);

        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return in_array($host, ['id.example.com', 'api.example.com'], true) ? ['93.184.215.14'] : parent::resolve($host);
            }
        });

        Http::fake([
            self::ISSUER.'/.well-known/openid-configuration' => Http::response([
                'issuer' => self::ISSUER,
                'authorization_endpoint' => self::ISSUER.'/authorize',
                'token_endpoint' => self::ISSUER.'/token',
            ]),
            self::ISSUER.'/token' => fn (Request $request) => isset($this->grants[$request['grant_type']]['error'])
                ? Http::response($this->grants[$request['grant_type']], 400)
                : Http::response($this->grants[$request['grant_type']]),
            'api.example.com/*' => Http::response(['ok' => true]),
        ]);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function credential(array $config = []): Credential
    {
        return Credential::factory()->for($this->workspace)->create([
            'id' => $this->settingId('orders'),
            'description' => 'Orders API',
            'type' => 'oidc_exchange',
            'config' => ['provider' => $this->provider->id, 'method' => 'token_exchange', 'scope' => 'orders:read', 'audience' => 'orders-api', 'resource' => null, ...$config],
        ]);
    }

    private function signedIn(?string $refreshToken = 'sam-refresh-token'): OidcIdentity
    {
        return OidcIdentity::create(['oidc_provider_id' => $this->provider->id, 'user_id' => $this->sam->id, 'subject' => 'sam-1', 'refresh_token' => $refreshToken]);
    }

    private function runAsSam(Credential $credential): Execution
    {
        $workflow = $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'call' => ['core.http_request', ['url' => 'https://api.example.com/orders', 'credential' => $credential->id]]],
            ['start->call'],
        ), $this->workspace);

        return $this->app->make(Engine::class)->start($workflow, [], $this->sam)->refresh();
    }

    /**
     * The requests sent to the provider's token endpoint, in order.
     *
     * @return list<array<string, mixed>>
     */
    private function tokenRequests(): array
    {
        return Http::recorded(fn (Request $request) => $request->url() === self::ISSUER.'/token')->map(fn (array $pair) => $pair[0]->data())->values()->all();
    }

    public function test_a_token_exchange_swaps_the_persons_sign_in_for_a_token_to_the_service(): void
    {
        $this->signedIn();

        $execution = $this->runAsSam($this->credential());

        $this->assertSame(ExecutionStatus::Complete, $execution->status);
        [$refresh, $exchange] = $this->tokenRequests();
        $this->assertSame(['refresh_token', 'sam-refresh-token'], [$refresh['grant_type'], $refresh['refresh_token']]);
        $this->assertArrayNotHasKey('scope', $refresh);
        $this->assertSame(
            ['urn:ietf:params:oauth:grant-type:token-exchange', 'sam-sign-in-token', 'urn:ietf:params:oauth:token-type:access_token', 'orders-api', 'orders:read'],
            [$exchange['grant_type'], $exchange['subject_token'], $exchange['subject_token_type'], $exchange['audience'], $exchange['scope']],
        );
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.example.com/orders' && $request->hasHeader('Authorization', 'Bearer sam-orders-token'));
    }

    public function test_the_exchanged_token_is_kept_until_it_is_about_to_expire(): void
    {
        $this->signedIn();
        $credential = $this->credential();

        $this->runAsSam($credential);
        $this->runAsSam($credential);
        $this->assertCount(2, $this->tokenRequests());

        $this->travel(10)->minutes();
        $this->runAsSam($credential);
        $this->assertCount(4, $this->tokenRequests());
    }

    public function test_changing_what_the_credential_asks_for_exchanges_again(): void
    {
        $this->signedIn();
        $credential = $this->credential();
        $this->runAsSam($credential);

        $credential->update(['config' => [...$credential->config, 'scope' => 'orders:write']]);
        $this->runAsSam($credential);

        $this->assertSame('orders:write', $this->tokenRequests()[3]['scope']);
    }

    public function test_the_refresh_token_method_redeems_the_sign_in_for_the_services_scopes_directly(): void
    {
        $this->signedIn();
        $this->grants['refresh_token'] = ['access_token' => 'sam-graph-token', 'refresh_token' => 'rotated-refresh-token', 'expires_in' => 600];

        $execution = $this->runAsSam($this->credential(['method' => 'refresh_token', 'scope' => 'api://orders/.default', 'audience' => null]));

        $this->assertSame(ExecutionStatus::Complete, $execution->status);
        $this->assertSame([['grant_type' => 'refresh_token', 'refresh_token' => 'sam-refresh-token', 'scope' => 'api://orders/.default']], $this->tokenRequests());
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer sam-graph-token'));
        $this->assertSame('rotated-refresh-token', OidcIdentity::sole()->refresh_token);
    }

    public function test_someone_with_no_kept_sign_in_is_told_to_sign_in_again(): void
    {
        $this->signedIn(refreshToken: null);

        $execution = $this->runAsSam($this->credential());

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertStringStartsWith('Sign out, then sign in with Acme ID again', $this->stepFor($execution, 'call')->error['message']);
        $this->assertSame([], $this->tokenRequests());
    }

    public function test_a_refusal_from_the_provider_fails_the_step_and_calls_nothing(): void
    {
        $this->signedIn();
        $this->grants['urn:ietf:params:oauth:grant-type:token-exchange'] = ['error' => 'access_denied', 'error_description' => 'Sam may not use orders-api.'];

        $execution = $this->runAsSam($this->credential());

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertSame('Acme ID refused the token request: Sam may not use orders-api.', $this->stepFor($execution, 'call')->error['message']);
        Http::assertNotSent(fn (Request $request) => str_starts_with($request->url(), 'https://api.example.com'));
    }

    public function test_a_credential_whose_provider_was_turned_off_fails_the_step(): void
    {
        $this->signedIn();
        $this->provider->update(['enabled' => false]);

        $execution = $this->runAsSam($this->credential());

        $this->assertSame('The sign-in provider behind the credential "Orders API" was removed or turned off.', $this->stepFor($execution, 'call')->error['message']);
    }

    public function test_signing_in_keeps_the_refresh_token_only_while_a_credential_exchanges_that_providers_sign_in(): void
    {
        $claims = ['sub' => 'sam-1', 'email' => $this->sam->email, 'email_verified' => true];
        $identity = $this->signedIn(refreshToken: null);

        app(OidcSignIn::class)->resolveUser($this->provider, $claims, 'first-refresh-token');
        $this->assertNull($identity->refresh()->refresh_token);

        $this->credential();
        app(OidcSignIn::class)->resolveUser($this->provider, $claims, 'second-refresh-token');
        $this->assertSame('second-refresh-token', $identity->refresh()->refresh_token);
        $this->assertStringNotContainsString('second-refresh-token', (string) $identity->getRawOriginal('refresh_token'));
    }

    public function test_the_connections_page_says_whether_the_persons_sign_in_can_be_used(): void
    {
        $this->credential();
        $identity = $this->signedIn(refreshToken: null);

        Livewire::actingAs($this->sam)->test('pages::settings.connections')->assertSee(['Orders API', 'Needs a new sign-in']);

        $identity->update(['refresh_token' => 'sam-refresh-token']);

        Livewire::actingAs($this->sam)->test('pages::settings.connections')->assertSee('Uses your sign-in')->assertDontSee('Needs a new sign-in');
    }
}
