<?php

namespace Tests\Feature\Integrations;

use App\Engine\Engine;
use App\Engine\Redactor;
use App\Enums\ExecutionStatus;
use App\Enums\WorkspaceRole;
use App\Models\AuditLog;
use App\Models\Credential;
use App\Models\Execution;
use App\Models\OidcIdentity;
use App\Models\OidcProvider;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Services\OidcSignIn;
use App\Support\HostResolver;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

/**
 * OIDC token exchange credentials: the organization's sign-in provider swaps
 * the sign-in of the person who started a run for a token to another
 * service, so the run calls it as that person, and as nobody else.
 */
class OidcTokenExchangeTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    private const ISSUER = 'https://id.example.com';

    private Workspace $workspace;

    private OidcProvider $provider;

    private User $sam;

    /**
     * What the fake provider's token endpoint answers, by grant type: a
     * response, or a function of the request that returns one. By default
     * a person's refresh token "sam-refresh-token" becomes "sam-sign-in-token",
     * which is exchanged for "sam-orders-token".
     *
     * @var array<string, array<string, mixed>|Closure(Request): array<string, mixed>>
     */
    private array $grants;

    /**
     * What the orders API answers: a status and a body.
     *
     * @var array{0: int, 1: array<string, mixed>}
     */
    private array $api = [200, ['ok' => true]];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->grants = [
            'refresh_token' => fn (Request $request) => ['access_token' => str_replace('-refresh-token', '-sign-in-token', (string) $request['refresh_token']), 'expires_in' => 300],
            'urn:ietf:params:oauth:grant-type:token-exchange' => fn (Request $request) => ['access_token' => str_replace('-sign-in-token', '-orders-token', (string) $request['subject_token']), 'expires_in' => 600],
        ];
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
            self::ISSUER.'/token' => function (Request $request) {
                $grant = $this->grants[$request['grant_type']];
                $answer = $grant instanceof Closure ? $grant($request) : $grant;

                return Http::response($answer, isset($answer['error']) ? 400 : 200);
            },
            'api.example.com/*' => fn () => Http::response($this->api[1], $this->api[0]),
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

    private function signedIn(?string $refreshToken = 'sam-refresh-token', ?User $user = null): OidcIdentity
    {
        $user ??= $this->sam;

        return OidcIdentity::create(['oidc_provider_id' => $this->provider->id, 'user_id' => $user->id, 'subject' => $user->is($this->sam) ? 'sam-1' : $user->id, 'refresh_token' => $refreshToken]);
    }

    /**
     * A workflow whose one step calls the orders API with the credential.
     */
    private function ordersWorkflow(Credential $credential): Workflow
    {
        return $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'call' => ['core.http_request', ['url' => 'https://api.example.com/orders', 'credential' => $credential->id]]],
            ['start->call'],
        ), $this->workspace);
    }

    private function runAs(?User $user, Workflow $workflow): Execution
    {
        return $this->app->make(Engine::class)->start($workflow, [], $user)->refresh();
    }

    private function runAsSam(Credential $credential): Execution
    {
        return $this->runAs($this->sam, $this->ordersWorkflow($credential));
    }

    /**
     * The Authorization headers sent to the orders API, in order.
     *
     * @return list<string>
     */
    private function sentToTheApi(): array
    {
        return Http::recorded(fn (Request $request) => str_starts_with($request->url(), 'https://api.example.com'))->map(fn (array $pair) => $pair[0]->header('Authorization')[0])->values()->all();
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

    public function test_each_person_calls_the_service_with_their_own_token(): void
    {
        $ada = User::factory()->memberOf($this->workspace, WorkspaceRole::Editor)->create();
        $this->signedIn();
        $this->signedIn('ada-refresh-token', $ada);
        $workflow = $this->ordersWorkflow($this->credential());

        $this->assertSame(ExecutionStatus::Complete, $this->runAs($this->sam, $workflow)->status);
        $this->assertSame(ExecutionStatus::Complete, $this->runAs($ada, $workflow)->status);

        $this->assertSame(['Bearer sam-orders-token', 'Bearer ada-orders-token'], $this->sentToTheApi());
    }

    public function test_a_refusal_from_the_service_fails_the_run(): void
    {
        $this->signedIn();
        $this->api = [403, ['message' => 'No access to EU orders']];

        $execution = $this->runAsSam($this->credential());

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertSame('HTTP 403 Forbidden', $this->stepFor($execution, 'call')->error['message']);
    }

    public function test_a_run_nobody_started_fails_at_the_step_without_calling_anything(): void
    {
        $this->signedIn();

        $execution = $this->runAs(null, $this->ordersWorkflow($this->credential()));

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertStringContainsString('nobody started this one', $this->stepFor($execution, 'call')->error['message']);
        Http::assertNothingSent();
    }

    public function test_a_person_who_left_the_workspace_is_no_longer_acted_as(): void
    {
        $this->signedIn();
        $this->sam->workspaces()->detach($this->workspace);

        $execution = $this->runAsSam($this->credential());

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertStringContainsString('Sam Lee no longer belongs to this workspace', $this->stepFor($execution, 'call')->error['message']);
        Http::assertNothingSent();
    }

    public function test_a_run_another_workflow_started_acts_as_the_same_person(): void
    {
        $this->signedIn();
        $parent = $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'child' => ['core.run_workflow', ['workflow' => $this->ordersWorkflow($this->credential())->id, 'mode' => 'sync']]],
            ['start->child'],
        ), $this->workspace);

        $this->assertSame(ExecutionStatus::Complete, $this->runAs($this->sam, $parent)->status);
        $this->assertSame(['Bearer sam-orders-token'], $this->sentToTheApi());
    }

    public function test_the_persons_token_is_masked_wherever_the_run_shows_it(): void
    {
        $this->signedIn();
        $this->api = [200, ['note' => 'called with sam-orders-token']];

        $execution = $this->runAsSam($this->credential());

        $this->assertSame('called with '.Redactor::MASK, $this->stepFor($execution, 'call')->output['body']['note']);
    }

    public function test_the_first_use_in_a_run_is_written_to_the_audit_log_once(): void
    {
        $this->signedIn();
        $credential = $this->credential();
        $workflow = $this->publishedWorkflow($this->graph(
            [
                'start' => 'core.manual_trigger',
                'first' => ['core.http_request', ['url' => 'https://api.example.com/orders', 'credential' => $credential->id]],
                'second' => ['core.http_request', ['url' => 'https://api.example.com/orders/1', 'credential' => $credential->id]],
            ],
            ['start->first', 'first->second'],
        ), $this->workspace);

        $execution = $this->runAs($this->sam, $workflow);

        $entry = AuditLog::query()->where('action', 'credential.used_as_person')->sole();
        $this->assertSame([$this->sam->id, $credential->id, $execution->id], [$entry->user_id, $entry->subject_id, $entry->metadata['execution_id']]);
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
}
