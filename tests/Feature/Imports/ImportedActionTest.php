<?php

namespace Tests\Feature\Imports;

use App\Engine\ImportedApis;
use App\Engine\NodeRegistry;
use App\Enums\ExecutionStatus;
use App\Models\ApiImport;
use App\Models\Credential;
use App\Models\Organization;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Services\Workflows;
use App\Support\HostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class ImportedActionTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    private Workspace $workspace;

    private ApiImport $import;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->workspace = Workspace::factory()->create();
        $this->import = app(ImportedApis::class)->import($this->workspace->organization, (string) file_get_contents(base_path('tests/Fixtures/OpenApi/helpdesk.yaml')))['import'];

        Credential::factory()->for($this->workspace)->create([
            'id' => $this->settingId('helpdesk'), 'description' => 'helpdesk', 'type' => 'api_token',
            'config' => ['header' => 'Authorization', 'prefix' => 'Bearer', 'token' => 'secret-token'],
        ]);

        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return match ($host) {
                    'eu.helpdesk.example.com' => ['93.184.215.14'],
                    'files.example.net' => ['93.184.215.16'],
                    default => parent::resolve($host),
                };
            }
        });
    }

    private function type(string $key): string
    {
        return "api.{$this->import->slug}.{$key}";
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>|null  $retry
     */
    private function runAction(string $key, array $config, ?array $retry = null): mixed
    {
        $workflow = $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'call' => [$this->type($key), ['credential' => $this->settingId('helpdesk'), ...$config], $retry]],
            ['start->call'],
        ), $this->workspace);

        return $this->runWorkflow($workflow);
    }

    public function test_importing_keeps_the_api_and_each_action_under_a_type_of_its_own(): void
    {
        $this->assertSame('Acme Helpdesk', $this->import->name);
        $this->assertMatchesRegularExpression('/^acme-helpdesk-[a-z0-9]{4}$/', $this->import->slug);
        $this->assertSame(['list_tickets', 'create_ticket', 'get_ticket'], $this->import->actions()->orderBy('id')->pluck('key')->all());

        $node = app(NodeRegistry::class)->make($this->type('get_ticket'));

        $this->assertSame('Get ticket', $node->label());
        $this->assertSame('Acme Helpdesk', $node->category());
        $this->assertSame(['credential', 'id'], array_map(fn ($field) => $field->name, $node->inputs()));
        $this->assertSame(['api_token', 'delegated_access'], $node->inputs()[0]->credentialTypes, 'A bearer token can also be the caller\'s.');
        $this->assertSame($this->type('get_ticket'), $node->describe()['type']);
        $this->assertSame(['id', 'subject', 'requester'], array_map(fn ($output) => $output->name, $node->outputs()[2]->children));
        $this->assertFalse(app(NodeRegistry::class)->has("api.{$this->import->slug}.no_such_action"));
    }

    public function test_an_action_sends_its_path_query_headers_body_and_credential(): void
    {
        Http::fake(['eu.helpdesk.example.com/*' => Http::response(['id' => 7, 'subject' => 'Printer'], 201, ['Content-Type' => 'application/json'])]);

        $execution = $this->runAction('create_ticket', ['subject' => '{{ "Print" ~ "er" }}', 'priority' => '2', 'urgent' => true]);

        $this->assertSame(ExecutionStatus::Complete, $execution->status);
        $output = $this->stepFor($execution, 'call')->output;
        $this->assertSame([201, ['id' => 7, 'subject' => 'Printer']], [$output['status'], $output['body']]);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'https://eu.helpdesk.example.com/api/tickets'
            && $request->header('Authorization') === ['Bearer secret-token']
            && $request->data() === ['subject' => 'Printer', 'priority' => '2', 'urgent' => true]);

        Http::fake(['eu.helpdesk.example.com/*' => Http::response([], 200, ['Content-Type' => 'application/json'])]);
        $this->runAction('list_tickets', ['status' => 'open', 'x_request_id' => 'abc']);
        $this->runAction('get_ticket', ['id' => '12/34']);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://eu.helpdesk.example.com/api/tickets?status=open' && $request->header('X-Request-Id') === ['abc']);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://eu.helpdesk.example.com/api/tickets/12%2F34');
    }

    private function useKeyHeaderCredential(): void
    {
        Credential::query()->whereKey($this->settingId('helpdesk'))->sole()->update(['config' => ['header' => 'X-Api-Key', 'prefix' => '', 'token' => 'secret-key']]);
    }

    public function test_a_redirect_to_another_host_gets_no_credential_headers_or_query(): void
    {
        $this->useKeyHeaderCredential();
        Http::fake([
            'eu.helpdesk.example.com/*' => Http::response('', 302, ['Location' => 'https://files.example.net/tickets.json']),
            'files.example.net/*' => Http::response([], 200, ['Content-Type' => 'application/json']),
        ]);

        $execution = $this->runAction('list_tickets', ['status' => 'open', 'x_request_id' => 'abc']);

        $this->assertSame(ExecutionStatus::Complete, $execution->status);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://eu.helpdesk.example.com/api/tickets?status=open'
            && $request->header('X-Api-Key') === ['secret-key'] && $request->header('X-Request-Id') === ['abc']);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://files.example.net/tickets.json'
            && ! $request->hasHeader('X-Api-Key') && ! $request->hasHeader('X-Request-Id'));
    }

    public function test_a_redirect_on_the_apis_own_host_keeps_the_credential_and_headers(): void
    {
        $this->useKeyHeaderCredential();
        Http::fake([
            'eu.helpdesk.example.com/api/tickets*' => Http::response('', 301, ['Location' => '/api/v2/tickets?status=open']),
            'eu.helpdesk.example.com/api/v2/*' => Http::response([], 200, ['Content-Type' => 'application/json']),
        ]);

        $this->runAction('list_tickets', ['status' => 'open', 'x_request_id' => 'abc']);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://eu.helpdesk.example.com/api/v2/tickets?status=open'
            && $request->header('X-Api-Key') === ['secret-key'] && $request->header('X-Request-Id') === ['abc']);
    }

    public function test_an_error_answer_fails_the_step_and_only_server_errors_are_retried(): void
    {
        Http::fake(['eu.helpdesk.example.com/*' => Http::response(['message' => 'No such ticket'], 404, ['Content-Type' => 'application/json'])]);

        $execution = $this->runAction('get_ticket', ['id' => '1'], ['max_retries' => 2, 'backoff_seconds' => 0]);

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertSame(1, $execution->steps()->where('node_id', 'call')->count());
        $this->assertSame(['message' => 'No such ticket'], $this->stepFor($execution, 'call')->output['body']);
        Http::assertSentCount(1);
    }

    public function test_a_workflow_cannot_publish_without_the_required_fields(): void
    {
        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(
            ['start' => 'core.manual_trigger', 'call' => [$this->type('create_ticket'), []]],
            ['start->call'],
        )]);

        try {
            app(Workflows::class)->publish($workflow);
            $this->fail('Publishing should have been refused.');
        } catch (ValidationException $e) {
            $problems = implode(' ', $e->errors()['graph']);
            $this->assertStringContainsString('Credential', $problems);
            $this->assertStringContainsString('Subject', $problems);
        }
    }

    public function test_another_organizations_imported_action_is_unknown_to_it(): void
    {
        $other = Workspace::factory()->for(Organization::factory())->create();
        $workflow = Workflow::factory()->for($other)->create(['draft_graph' => $this->graph(
            ['start' => 'core.manual_trigger', 'call' => [$this->type('list_tickets'), []]],
            ['start->call'],
        )]);

        try {
            app(Workflows::class)->publish($workflow);
            $this->fail('Publishing should have been refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('unknown type', implode(' ', $e->errors()['graph']));
        }

        $execution = $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'call' => [$this->type('list_tickets'), []]],
            ['start->call'],
        ), $other));

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertStringContainsString('not installed', $this->stepFor($execution, 'call')->error['message']);
        Http::assertNothingSent();
    }

    public function test_an_api_without_an_address_fails_without_calling_anything(): void
    {
        $this->import->update(['base_url' => '']);

        $execution = $this->runAction('list_tickets', []);

        $this->assertSame(__('imports.no_base_url'), $this->stepFor($execution, 'call')->error['message']);
        Http::assertNothingSent();
    }
}
