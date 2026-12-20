<?php

namespace Tests\Feature\Integrations;

use App\Engine\NodeRegistry;
use App\Enums\DelegatedAccessMethod;
use App\Enums\StepStatus;
use App\Enums\WorkspaceRole;
use App\Models\ApiAction;
use App\Models\ApiImport;
use App\Models\AuditLog;
use App\Models\DelegatedAccess;
use App\Models\DelegatedAccessToken;
use App\Models\Execution;
use App\Models\OidcIdentity;
use App\Models\OidcProvider;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Services\ManualRuns;
use App\Support\HostResolver;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

/**
 * Steps that call another service as the person who started the run, with a
 * token the organization's sign-in provider issues for that person.
 */
class DelegatedAccessTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    private const ISSUER = 'https://id.example.com';

    private Workspace $workspace;

    private OidcProvider $provider;

    private User $dana;

    /**
     * The token endpoint's requests, as form fields.
     *
     * @var list<array<string, string>>
     */
    private array $tokenRequests = [];

    /**
     * What the token endpoint answers next, when not a token.
     *
     * @var array{0: array<string, mixed>, 1: int}|null
     */
    private ?array $tokenError = null;

    /**
     * What the orders service answers at a path, instead of a refund.
     *
     * @var array<string, PromiseInterface>
     */
    private array $ordersAnswers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return ['id.example.com' => ['93.184.215.14'], 'orders.example.com' => ['93.184.215.15']][$host] ?? [];
            }
        });

        Http::preventStrayRequests();
        Http::fake([
            self::ISSUER.'/.well-known/openid-configuration' => Http::response([
                'issuer' => self::ISSUER,
                'authorization_endpoint' => self::ISSUER.'/authorize',
                'token_endpoint' => self::ISSUER.'/token',
            ]),
            self::ISSUER.'/token' => function (Request $request) {
                $this->tokenRequests[] = $request->data();

                if ($this->tokenError !== null) {
                    return Http::response(...$this->tokenError);
                }

                return Http::response([
                    'access_token' => 'issued-'.count($this->tokenRequests),
                    'expires_in' => 3600,
                    'scope' => $request->data()['scope'] ?? null,
                    'refresh_token' => 'rotated-refresh',
                ]);
            },
            'orders.example.com/*' => fn (Request $request) => $this->ordersAnswers[parse_url($request->url(), PHP_URL_PATH)] ?? Http::response(['refunded' => true]),
        ]);

        $this->workspace = Workspace::factory()->create();
        $this->provider = OidcProvider::factory()->for($this->workspace->organization)->create(['name' => 'Contoso ID', 'issuer' => self::ISSUER, 'client_id' => 'wag-run']);
        $this->dana = User::factory()->memberOf($this->workspace, WorkspaceRole::Editor)->create(['name' => 'Dana Kim']);
        OidcIdentity::query()->create(['oidc_provider_id' => $this->provider->id, 'user_id' => $this->dana->id, 'subject' => 'dana', 'refresh_token' => 'dana-refresh']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function entry(array $attributes = []): DelegatedAccess
    {
        return DelegatedAccess::factory()->for($this->provider, 'provider')->create(['name' => 'Orders API', 'scopes' => 'api://orders/Orders.Refund', ...$attributes]);
    }

    private function refundWorkflow(DelegatedAccess $entry): Workflow
    {
        return $this->publishedWorkflow($this->graph([
            'start' => 'core.manual_trigger',
            'refund' => ['core.http_request', ['method' => 'POST', 'url' => 'https://orders.example.com/refund', 'credential' => $entry->reference()]],
        ], ['start->refund']), $this->workspace);
    }

    private function runAs(Workflow $workflow, ?User $user): Execution
    {
        return $user === null
            ? $this->runWorkflow($workflow)
            : app(ManualRuns::class)->start($workflow, $user)->refresh();
    }

    public function test_a_step_calls_the_service_with_a_token_the_provider_issued_for_the_person_who_started_the_run(): void
    {
        $entry = $this->entry();

        $execution = $this->runAs($this->refundWorkflow($entry), $this->dana);

        $this->assertSame(StepStatus::Complete, $this->stepFor($execution, 'refund')->status);
        $this->assertSame($this->dana->id, $execution->acts_as);
        $this->assertSame([['grant_type' => 'refresh_token', 'refresh_token' => 'dana-refresh', 'scope' => 'api://orders/Orders.Refund']], $this->tokenRequests);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://orders.example.com/refund' && $request->header('Authorization') === ['Bearer issued-1']);

        $this->assertSame('rotated-refresh', OidcIdentity::sole()->refresh_token, 'A provider that rotates refresh tokens gets the new one next time.');
        $this->assertDatabaseMissing('delegated_access_tokens', ['access_token' => 'issued-1']);
        $this->assertSame(1, AuditLog::query()->where('action', 'delegated_access.used')->where('subject_id', $entry->id)->count());
    }

    public function test_a_kept_token_is_used_again_until_it_nearly_expires(): void
    {
        $workflow = $this->refundWorkflow($this->entry());

        $this->runAs($workflow, $this->dana);
        $this->runAs($workflow, $this->dana);
        $this->assertCount(1, $this->tokenRequests);

        $this->travel(3550)->seconds();
        $this->runAs($workflow, $this->dana);
        $this->assertCount(2, $this->tokenRequests);
    }

    public function test_token_exchange_and_on_behalf_of_ask_the_provider_with_their_own_grants(): void
    {
        $exchange = $this->entry(['name' => 'Exchange', 'method' => DelegatedAccessMethod::TokenExchange, 'audience' => 'api://orders', 'scopes' => 'orders:refund']);
        $this->runAs($this->refundWorkflow($exchange), $this->dana);

        $this->assertSame(['grant_type' => 'refresh_token', 'refresh_token' => 'dana-refresh'], $this->tokenRequests[0]);
        $this->assertSame([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:token-exchange',
            'subject_token' => 'issued-1',
            'subject_token_type' => 'urn:ietf:params:oauth:token-type:access_token',
            'requested_token_type' => 'urn:ietf:params:oauth:token-type:access_token',
            'audience' => 'api://orders',
            'scope' => 'orders:refund',
        ], $this->tokenRequests[1]);

        $this->tokenRequests = [];
        $onBehalf = $this->entry(['name' => 'On behalf', 'method' => DelegatedAccessMethod::OnBehalfOf]);
        $this->runAs($this->refundWorkflow($onBehalf), $this->dana);

        $this->assertSame('wag-run/.default', $this->tokenRequests[0]['scope']);
        $this->assertSame([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => 'issued-1',
            'requested_token_use' => 'on_behalf_of',
            'scope' => 'api://orders/Orders.Refund',
        ], $this->tokenRequests[1]);
    }

    public function test_a_step_never_sends_the_callers_token_to_an_address_the_entry_does_not_allow(): void
    {
        $entry = $this->entry(['addresses' => 'https://orders.example.com/v1']);
        $workflow = $this->publishedWorkflow($this->graph([
            'start' => 'core.manual_trigger',
            'leak' => ['core.http_request', ['method' => 'GET', 'url' => 'https://orders.example.com/v1-other/steal', 'credential' => $entry->reference()]],
        ], ['start->leak']), $this->workspace);

        $execution = $this->runAs($workflow, $this->dana);

        $step = $this->stepFor($execution, 'leak');
        $this->assertSame(StepStatus::Failed, $step->status);
        $this->assertStringContainsString('sends tokens only to the addresses an admin set for it', (string) $step->error['message']);
        $this->assertSame([], $this->tokenRequests);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'orders.example.com'));

        $this->assertTrue($entry->allowsUrl('https://orders.example.com/v1/refund'));
        $this->assertFalse($entry->allowsUrl('http://orders.example.com/v1/refund'));
        $this->assertFalse($entry->allowsUrl('https://orders.example.com.attacker.test/v1'));
    }

    public function test_a_step_never_sends_the_callers_token_outside_the_entrys_path_by_dot_segments_or_a_redirect(): void
    {
        $this->ordersAnswers = [
            '/v1/moved' => Http::response('', 302, ['Location' => 'https://orders.example.com/other/collect']),
            '/v1/moved-in' => Http::response('', 302, ['Location' => 'https://orders.example.com/v1/refund']),
        ];
        $entry = $this->entry(['addresses' => 'https://orders.example.com/v1']);
        $call = fn (string $url) => $this->runAs($this->publishedWorkflow($this->graph([
            'start' => 'core.manual_trigger',
            'call' => ['core.http_request', ['method' => 'GET', 'url' => $url, 'credential' => $entry->reference()]],
        ], ['start->call']), $this->workspace), $this->dana);

        foreach (['https://orders.example.com/v1/../other/collect', 'https://orders.example.com/v1/%2e%2e/other/collect'] as $url) {
            $this->assertFalse($entry->allowsUrl($url), $url);
            $this->assertSame(StepStatus::Failed, $this->stepFor($call($url), 'call')->status, $url);
        }

        $this->assertSame(StepStatus::Failed, $this->stepFor($call('https://orders.example.com/v1/moved'), 'call')->status);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'other') && $request->hasHeader('Authorization'));

        $this->assertSame(StepStatus::Complete, $this->stepFor($call('https://orders.example.com/v1/moved-in'), 'call')->status);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://orders.example.com/v1/refund' && $request->header('Authorization') === ['Bearer issued-1']);
    }

    /**
     * An action of an API imported from an OpenAPI file, on the orders host.
     *
     * @param  array<string, mixed>  $auth
     */
    private function importedAction(array $auth, string $path = '/refund'): ApiAction
    {
        $import = ApiImport::factory()->for($this->workspace->organization)->create(['name' => 'Orders', 'base_url' => 'https://orders.example.com', 'auth' => $auth]);

        return ApiAction::factory()->for($import, 'import')->create(['key' => 'refund', 'method' => 'POST', 'path' => $path, 'label' => 'Refund']);
    }

    public function test_an_imported_api_that_takes_a_bearer_token_can_call_as_the_person_who_started_the_run(): void
    {
        $entry = $this->entry();
        $action = $this->importedAction(['credential_type' => 'api_token', 'header' => 'Authorization', 'prefix' => 'Bearer']);
        $workflow = $this->publishedWorkflow($this->graph([
            'start' => 'core.manual_trigger',
            'refund' => [$action->nodeType(), ['credential' => $entry->reference()]],
        ], ['start->refund']), $this->workspace);

        $this->assertSame(['api_token', 'delegated_access'], app(NodeRegistry::class)->make($action->nodeType())->inputs()[0]->credentialTypes);
        $list = ApiAction::factory()->for($action->import, 'import')->create(['key' => 'list_refunds', 'trigger_enabled' => true]);
        $this->assertSame(['api_token'], app(NodeRegistry::class)->make($list->triggerType())->inputs()[0]->credentialTypes, 'A check nobody started has nobody to act as.');

        $execution = $this->runAs($workflow, $this->dana);

        $this->assertSame(StepStatus::Complete, $this->stepFor($execution, 'refund')->status);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://orders.example.com/refund' && $request->header('Authorization') === ['Bearer issued-1']);
    }

    public function test_an_imported_api_never_gets_the_callers_token_outside_the_entrys_addresses(): void
    {
        $entry = $this->entry(['addresses' => 'https://orders.example.com/v1']);
        $action = $this->importedAction(['credential_type' => 'oauth2', 'authorize_url' => 'https://orders.example.com/authorize', 'token_url' => 'https://orders.example.com/token', 'scopes' => []]);
        $workflow = $this->publishedWorkflow($this->graph([
            'start' => 'core.manual_trigger',
            'refund' => [$action->nodeType(), ['credential' => $entry->reference()]],
        ], ['start->refund']), $this->workspace);

        $step = $this->stepFor($this->runAs($workflow, $this->dana), 'refund');

        $this->assertSame(StepStatus::Failed, $step->status);
        $this->assertStringContainsString('sends tokens only to the addresses an admin set for it', (string) $step->error['message']);
        $this->assertSame([], $this->tokenRequests);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'orders.example.com'));
    }

    public function test_an_imported_api_with_its_own_key_header_or_basic_auth_takes_no_delegated_access(): void
    {
        $entry = $this->entry();

        foreach ([['credential_type' => 'api_token', 'header' => 'X-Api-Key', 'prefix' => ''], ['credential_type' => 'http_basic']] as $auth) {
            $action = $this->importedAction($auth);
            $this->assertNotContains('delegated_access', app(NodeRegistry::class)->make($action->nodeType())->inputs()[0]->credentialTypes);

            $workflow = $this->publishedWorkflow($this->graph([
                'start' => 'core.manual_trigger',
                'refund' => [$action->nodeType(), ['credential' => $entry->reference()]],
            ], ['start->refund']), $this->workspace);

            $step = $this->stepFor($this->runAs($workflow, $this->dana), 'refund');
            $this->assertSame(StepStatus::Failed, $step->status);
            $this->assertSame(__('imports.credential_unusable'), $step->error['message']);
        }

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'orders.example.com'));
    }

    public function test_addresses_can_allow_any_subdomain_or_any_path_with_a_star(): void
    {
        $subdomains = $this->entry(['name' => 'Homelab', 'addresses' => 'https://*.example.com']);
        $this->assertTrue($subdomains->allowsUrl('https://grafana.example.com/api/user'));
        $this->assertTrue($subdomains->allowsUrl('https://a.b.example.com'));
        $this->assertFalse($subdomains->allowsUrl('https://example.com/api'), 'The bare domain is not a subdomain.');
        $this->assertFalse($subdomains->allowsUrl('https://evil-example.com'));
        $this->assertFalse($subdomains->allowsUrl('https://grafana.example.com.attacker.test'));
        $this->assertFalse($subdomains->allowsUrl('http://grafana.example.com'));

        $paths = $this->entry(['name' => 'API', 'addresses' => "https://example.com/*\nhttps://orders.example.com/v2/*"]);
        $this->assertTrue($paths->allowsUrl('https://example.com/anything/at/all'));
        $this->assertTrue($paths->allowsUrl('https://orders.example.com/v2/refund'));
        $this->assertFalse($paths->allowsUrl('https://orders.example.com/v2-beta/refund'));
        $this->assertFalse($paths->allowsUrl('https://sub.example.com/'));

        $workflow = $this->publishedWorkflow($this->graph([
            'start' => 'core.manual_trigger',
            'refund' => ['core.http_request', ['method' => 'POST', 'url' => 'https://orders.example.com/refund', 'credential' => $subdomains->reference()]],
        ], ['start->refund']), $this->workspace);

        $this->assertSame(StepStatus::Complete, $this->stepFor($this->runAs($workflow, $this->dana), 'refund')->status);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://orders.example.com/refund' && $request->header('Authorization') === ['Bearer issued-1']);
    }

    public function test_a_run_nobody_started_fails_the_step_without_asking_the_provider(): void
    {
        $execution = $this->runAs($this->refundWorkflow($this->entry()), null);

        $step = $this->stepFor($execution, 'refund');
        $this->assertSame(StepStatus::Failed, $step->status);
        $this->assertStringContainsString('"Orders API (as the caller)" acts as the person who started the run, and nobody started this one.', (string) $step->error['message']);
        $this->assertSame([], $this->tokenRequests);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'orders.example.com'));
    }

    public function test_a_sign_in_the_provider_no_longer_accepts_fails_the_step_and_is_not_kept(): void
    {
        $this->tokenError = [['error' => 'invalid_grant', 'error_description' => 'The refresh token has expired.'], 400];

        $execution = $this->runAs($this->refundWorkflow($this->entry()), $this->dana);

        $step = $this->stepFor($execution, 'refund');
        $this->assertSame(StepStatus::Failed, $step->status);
        $this->assertStringContainsString('Contoso ID no longer accepts Dana Kim\'s sign-in.', (string) $step->error['message']);
        $this->assertNull(OidcIdentity::sole()->refresh_token);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'orders.example.com'));
    }

    public function test_a_person_who_left_the_workspace_or_an_entry_not_offered_to_it_fails_the_step(): void
    {
        $workflow = $this->refundWorkflow($this->entry(['workspace_ids' => [Workspace::factory()->create()->id]]));
        $execution = $this->runAs($workflow, $this->dana);
        $this->assertStringContainsString('isn\'t offered to this workspace', (string) $this->stepFor($execution, 'refund')->error['message']);

        $workflow = $this->refundWorkflow($this->entry(['name' => 'Everywhere']));
        $this->dana->workspaces()->detach($this->workspace);
        $execution = $this->runAs($workflow, $this->dana);

        $this->assertStringContainsString('Dana Kim no longer belongs to this workspace', (string) $this->stepFor($execution, 'refund')->error['message']);
        $this->assertSame([], $this->tokenRequests);
    }

    public function test_a_run_another_run_started_acts_as_the_same_person(): void
    {
        $child = $this->refundWorkflow($this->entry());
        $parent = $this->publishedWorkflow($this->graph([
            'start' => 'core.manual_trigger',
            'child' => ['core.run_workflow', ['workflow' => $child->id, 'mode' => 'sync']],
        ], ['start->child']), $this->workspace);

        $this->runAs($parent, $this->dana);

        $this->assertSame($this->dana->id, Execution::query()->where('workflow_id', $child->id)->sole()->acts_as);
        $this->assertCount(1, DelegatedAccessToken::all());
    }
}
