<?php

namespace Tests\Feature\Integrations;

use App\Engine\Engine;
use App\Engine\Redactor;
use App\Enums\ExecutionStatus;
use App\Enums\WorkspaceRole;
use App\Models\AuditLog;
use App\Models\Credential;
use App\Models\Execution;
use App\Models\PersonalConnection;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Support\HostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

/**
 * Credentials each person connects for themselves: a run calls the other
 * service as the person who started it, and as nobody else.
 */
class PersonalConnectionsTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    private Workspace $workspace;

    private Credential $credential;

    private User $sam;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->workspace = Workspace::factory()->create();
        $this->sam = User::factory()->memberOf($this->workspace, WorkspaceRole::Viewer)->create(['name' => 'Sam Lee']);
        $this->credential = Credential::factory()->for($this->workspace)->create([
            'id' => $this->settingId('orders'),
            'description' => 'Orders API',
            'type' => 'oauth2',
            'per_person' => true,
            'config' => ['authorize_url' => 'https://auth.example.com/authorize', 'token_url' => 'https://auth.example.com/token', 'client_id' => 'client', 'client_secret' => 'app-secret-value', 'scope' => 'orders:read'],
        ]);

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
    private function connect(User $user, array $config): PersonalConnection
    {
        return PersonalConnection::factory()->create(['credential_id' => $this->credential->id, 'user_id' => $user->id, 'config' => $config]);
    }

    /**
     * A workflow whose one step calls the orders API with the credential.
     */
    private function ordersWorkflow(): Workflow
    {
        return $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'call' => ['core.http_request', ['url' => 'https://api.example.com/orders', 'credential' => $this->credential->id]]],
            ['start->call'],
        ), $this->workspace);
    }

    private function runAs(?User $user, ?Workflow $workflow = null): Execution
    {
        return $this->app->make(Engine::class)->start($workflow ?? $this->ordersWorkflow(), [], $user)->refresh();
    }

    public function test_a_run_calls_the_service_with_the_token_of_the_person_who_started_it(): void
    {
        Http::fake(['api.example.com/*' => Http::response(['ok' => true])]);
        $ada = User::factory()->memberOf($this->workspace, WorkspaceRole::Editor)->create();
        $this->connect($this->sam, ['access_token' => 'sam-access-token']);
        $this->connect($ada, ['access_token' => 'ada-access-token']);
        $workflow = $this->ordersWorkflow();

        $this->assertSame(ExecutionStatus::Complete, $this->runAs($this->sam, $workflow)->status);
        $this->assertSame(ExecutionStatus::Complete, $this->runAs($ada, $workflow)->status);

        $sent = Http::recorded()->map(fn (array $pair) => $pair[0]->header('Authorization')[0])->all();
        $this->assertSame(['Bearer sam-access-token', 'Bearer ada-access-token'], $sent);
    }

    public function test_a_refusal_from_the_service_fails_the_run(): void
    {
        Http::fake(['api.example.com/*' => Http::response(['message' => 'No access to EU orders'], 403)]);
        $this->connect($this->sam, ['access_token' => 'sam-access-token']);

        $execution = $this->runAs($this->sam);

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertSame('HTTP 403 Forbidden', $this->stepFor($execution, 'call')->error['message']);
    }

    public function test_a_run_nobody_started_fails_at_the_step_without_calling_the_service(): void
    {
        Http::fake();
        $this->connect($this->sam, ['access_token' => 'sam-access-token']);

        $execution = $this->runAs(null);

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertStringContainsString('nobody started this one', $this->stepFor($execution, 'call')->error['message']);
        Http::assertNothingSent();
    }

    public function test_a_person_who_has_not_connected_is_told_where_to_connect(): void
    {
        Http::fake();

        $execution = $this->runAs($this->sam);

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertSame(
            'Sam Lee hasn\'t connected their own account for "Orders API". Connect it at '.route('connections.edit').', then try again.',
            $this->stepFor($execution, 'call')->error['message'],
        );
        Http::assertNothingSent();
    }

    public function test_a_person_who_left_the_workspace_is_no_longer_acted_as(): void
    {
        Http::fake();
        $this->connect($this->sam, ['access_token' => 'sam-access-token']);
        $this->sam->workspaces()->detach($this->workspace);

        $execution = $this->runAs($this->sam);

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertStringContainsString('Sam Lee no longer belongs to this workspace', $this->stepFor($execution, 'call')->error['message']);
        Http::assertNothingSent();
    }

    public function test_a_run_another_workflow_started_acts_as_the_same_person(): void
    {
        Http::fake(['api.example.com/*' => Http::response(['ok' => true])]);
        $this->connect($this->sam, ['access_token' => 'sam-access-token']);
        $parent = $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'child' => ['core.run_workflow', ['workflow' => $this->ordersWorkflow()->id, 'mode' => 'sync']]],
            ['start->child'],
        ), $this->workspace);

        $this->assertSame(ExecutionStatus::Complete, $this->runAs($this->sam, $parent)->status);

        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer sam-access-token'));
    }

    public function test_an_expired_token_is_refreshed_onto_the_persons_connection_only(): void
    {
        Http::fake([
            'auth.example.com/token' => Http::response(['access_token' => 'fresh-access-token', 'expires_in' => 3600]),
            'api.example.com/*' => Http::response(['ok' => true]),
        ]);
        $connection = $this->connect($this->sam, ['access_token' => 'stale-access-token', 'refresh_token' => 'sam-refresh-token', 'expires_at' => now()->subMinute()->getTimestamp()]);

        $this->runAs($this->sam);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://auth.example.com/token' && $request['refresh_token'] === 'sam-refresh-token');
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer fresh-access-token'));
        $this->assertSame(['fresh-access-token', 'sam-refresh-token'], [$connection->refresh()->config['access_token'], $connection->config['refresh_token']]);
        $this->assertArrayNotHasKey('access_token', $this->credential->refresh()->config);
    }

    public function test_the_persons_token_is_masked_wherever_the_run_shows_it(): void
    {
        Http::fake(['api.example.com/*' => Http::response(['note' => 'signed in with plain-looking-words'])]);
        $this->connect($this->sam, ['access_token' => 'plain-looking-words']);

        $execution = $this->runAs($this->sam);

        $this->assertSame('signed in with '.Redactor::MASK, $this->stepFor($execution, 'call')->output['body']['note']);
    }

    public function test_the_first_use_in_a_run_is_written_to_the_audit_log_once(): void
    {
        Http::fake(['api.example.com/*' => Http::response(['ok' => true])]);
        $this->connect($this->sam, ['access_token' => 'sam-access-token']);
        $workflow = $this->publishedWorkflow($this->graph(
            [
                'start' => 'core.manual_trigger',
                'first' => ['core.http_request', ['url' => 'https://api.example.com/orders', 'credential' => $this->credential->id]],
                'second' => ['core.http_request', ['url' => 'https://api.example.com/orders/1', 'credential' => $this->credential->id]],
            ],
            ['start->first', 'first->second'],
        ), $this->workspace);

        $execution = $this->runAs($this->sam, $workflow);

        $entry = AuditLog::query()->where('action', 'credential.used_as_person')->sole();
        $this->assertSame([$this->sam->id, $this->credential->id, $execution->id], [$entry->user_id, $entry->subject_id, $entry->metadata['execution_id']]);
    }

    public function test_any_member_connects_their_own_account_and_the_tokens_stay_off_the_shared_setting(): void
    {
        $location = $this->actingAs($this->sam)->get(route('connections.connect', $this->credential))->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);
        $this->assertSame(['https://auth.example.com/authorize', 'client', 'orders:read'], [strtok((string) $location, '?'), $query['client_id'], $query['scope']]);

        Http::fake(['auth.example.com/token' => Http::response(['access_token' => 'sam-access-token', 'refresh_token' => 'sam-refresh-token', 'expires_in' => 3600])]);

        $this->get(route('integrations.oauth.callback', ['type' => 'oauth2', 'state' => $query['state'], 'code' => 'abc']))
            ->assertRedirect(route('connections.edit'))
            ->assertSessionHas('oauth_status');

        $connection = PersonalConnection::query()->where('user_id', $this->sam->id)->sole();
        $this->assertSame([$this->credential->id, 'sam-access-token', 'sam-refresh-token'], [$connection->credential_id, $connection->config['access_token'], $connection->config['refresh_token']]);
        $this->assertArrayNotHasKey('access_token', $this->credential->refresh()->config);
        $this->assertDatabaseHas('audit_logs', ['action' => 'credential.person_connected', 'user_id' => $this->sam->id]);
    }

    public function test_someone_outside_the_workspace_cannot_connect_to_its_credential(): void
    {
        $outsider = User::factory()->memberOf(Workspace::factory()->create(), WorkspaceRole::Admin)->create();

        $this->actingAs($outsider)->get(route('connections.connect', $this->credential))->assertNotFound();
    }

    public function test_a_credential_each_person_connects_cannot_be_connected_as_a_shared_one(): void
    {
        $admin = User::factory()->memberOf($this->workspace, WorkspaceRole::Admin)->create();

        $this->actingAs($admin)->get(route('workspaces.credentials.connect', [$this->workspace, $this->credential]))->assertNotFound();
    }

    public function test_an_admin_adds_a_credential_each_person_connects_without_connecting_an_account(): void
    {
        $admin = User::factory()->memberOf($this->workspace, WorkspaceRole::Admin)->create();

        Livewire::actingAs($admin)
            ->test('pages::workspaces.credentials', ['workspace' => $this->workspace])
            ->set('type', 'oauth2')
            ->set('perPerson', true)
            ->set('description', 'Tickets API')
            ->set('config.authorize_url', 'https://auth.example.com/authorize')
            ->set('config.token_url', 'https://auth.example.com/token')
            ->set('config.client_id', 'client')
            ->set('config.client_secret', 'secret')
            ->call('save')
            ->assertHasNoErrors()
            ->assertNoRedirect();

        $this->assertTrue($this->workspace->credentials()->where('description', 'Tickets API')->sole()->per_person);
    }

    public function test_the_connections_page_lists_what_a_person_can_connect_and_disconnects_it(): void
    {
        $this->ordersWorkflow()->update(['name' => 'Order lookup']);
        $this->connect($this->sam, ['access_token' => 'sam-access-token', 'account' => 'sam@example.com']);
        Credential::factory()->for($this->workspace)->create(['description' => 'Shared token']);

        Livewire::actingAs($this->sam)
            ->test('pages::settings.connections')
            ->assertSee(['Orders API', 'Connected as sam@example.com.', 'Can be used by: Order lookup'])
            ->assertDontSee('Shared token')
            ->call('disconnect', $this->credential->id)
            ->assertSee('Not connected');

        $this->assertDatabaseMissing('personal_connections', ['user_id' => $this->sam->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'credential.person_disconnected', 'user_id' => $this->sam->id]);
    }

    public function test_the_connections_page_leaves_out_other_workspaces_credentials(): void
    {
        $other = Workspace::factory()->create();
        Credential::factory()->for($other)->create(['description' => 'Elsewhere API', 'type' => 'oauth2', 'per_person' => true, 'config' => []]);

        Livewire::actingAs($this->sam)->test('pages::settings.connections')->assertSee('Orders API')->assertDontSee('Elsewhere API');
    }
}
