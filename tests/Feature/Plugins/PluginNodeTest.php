<?php

namespace Tests\Feature\Plugins;

use App\Enums\ExecutionStatus;
use App\Enums\StepStatus;
use App\Jobs\PollTrigger;
use App\Models\Credential;
use App\Models\Execution;
use App\Models\Organization;
use App\Models\Workflow;
use App\Models\WorkflowTrigger;
use App\Models\Workspace;
use App\Services\Workflows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InstallsPlugins;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

/**
 * TypeScript plugin nodes running for real: in the plugin host, in a
 * isolate, with ctx.http answered by PHP.
 */
class PluginNodeTest extends TestCase
{
    use InstallsPlugins, RefreshDatabase, RunsWorkflows;

    private const CREATE_ISSUE = '@wag-run/example-github:create_issue';

    private Workspace $workspace;

    private Credential $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->requirePluginHost();
        $this->setUpPlugins();
        Http::preventStrayRequests();

        $this->workspace = Workspace::factory()->create();
        $this->installPlugin($this->workspace->organization, $this->exampleGitHubPlugin());
        $this->token = Credential::factory()->for($this->workspace)->create([
            'type' => '@wag-run/example-github:token',
            'description' => 'GitHub',
            'config' => ['token' => 'ghp_secret'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function createIssueWorkflow(array $config = []): Workflow
    {
        return $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'issue' => [self::CREATE_ISSUE, [
                'credential' => $this->token->id, 'owner' => 'acme', 'repo' => 'app',
                'title' => 'Order {{ trigger.values.order }} failed', 'labels' => 'bug, ops', ...$config,
            ]]],
            ['start->issue'],
        ), $this->workspace);
    }

    public function test_a_plugin_action_creates_an_issue_with_the_token_php_adds(): void
    {
        Http::fake(['api.github.com/*' => Http::response([
            'id' => 2001, 'number' => 7, 'title' => 'Order 42 failed', 'html_url' => 'https://github.com/acme/app/issues/7',
            'state' => 'open', 'user' => ['login' => 'wag'], 'created_at' => '2026-12-05T10:00:00Z',
        ], 201, ['Content-Type' => 'application/json'])]);

        $execution = $this->runWorkflow($this->createIssueWorkflow(), ['values' => ['order' => 42]]);

        $this->assertSame(ExecutionStatus::Complete, $execution->status);
        $this->assertSame(['id' => '2001', 'number' => 7, 'title' => 'Order 42 failed', 'url' => 'https://github.com/acme/app/issues/7', 'state' => 'open', 'author' => 'wag', 'created_at' => '2026-12-05T10:00:00Z'], $this->stepFor($execution, 'issue')->output);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'https://api.github.com/repos/acme/app/issues'
            && $request->header('Authorization') === ['Bearer ghp_secret']
            && $request->data() === ['title' => 'Order 42 failed', 'body' => null, 'labels' => ['bug', 'ops']]);
    }

    public function test_a_refusal_from_the_service_fails_the_step_and_only_server_errors_are_retried(): void
    {
        Http::fake(['api.github.com/*' => Http::response(['message' => 'Not Found'], 404, ['Content-Type' => 'application/json'])]);

        $execution = $this->runWorkflow($this->createIssueWorkflow());
        $step = $this->stepFor($execution, 'issue');

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertSame('GitHub answered 404: Not Found', $step->error['message']);
        $this->assertSame(1, $execution->steps()->where('node_id', 'issue')->count(), 'a 404 is not retried');
    }

    public function test_a_plugin_cannot_reach_a_host_it_was_not_approved_for(): void
    {
        $this->installPlugin($this->workspace->organization, $this->probePlugin());
        $workflow = $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'fetch' => ['@test/probe:fetch', ['url' => 'https://elsewhere.example.net/data']]],
            ['start->fetch'],
        ), $this->workspace);

        $execution = $this->runWorkflow($workflow);

        $this->assertStringStartsWith('host_not_allowed: The plugin may not reach elsewhere.example.net.', $this->stepFor($execution, 'fetch')->error['message']);
        Http::assertNothingSent();
    }

    public function test_a_request_can_only_use_a_credential_chosen_in_the_nodes_own_fields(): void
    {
        $this->installPlugin($this->workspace->organization, $this->probePlugin());
        $other = Credential::factory()->for($this->workspace)->create(['type' => '@test/probe:key', 'description' => 'Other', 'config' => ['key' => 'not-for-you']]);
        $workflow = $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'fetch' => ['@test/probe:fetch', ['url' => 'https://api.example.com/data', 'use_credential' => $other->id]]],
            ['start->fetch'],
        ), $this->workspace);

        $execution = $this->runWorkflow($workflow);

        $this->assertStringStartsWith('credential_not_allowed:', $this->stepFor($execution, 'fetch')->error['message']);
        Http::assertNothingSent();
    }

    public function test_a_plugins_own_credential_type_authenticates_as_its_manifest_declares(): void
    {
        Http::fake(['api.example.com/*' => Http::response('ok')]);
        $this->installPlugin($this->workspace->organization, $this->probePlugin());
        $key = Credential::factory()->for($this->workspace)->create(['type' => '@test/probe:key', 'description' => 'Probe', 'config' => ['key' => 'k-123']]);
        $workflow = $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'fetch' => ['@test/probe:fetch', ['url' => 'https://api.example.com/data', 'credential' => $key->id]]],
            ['start->fetch'],
        ), $this->workspace);

        $execution = $this->runWorkflow($workflow);

        $this->assertSame(['status' => 200, 'body' => 'ok', 'headersType' => 'object'], $this->stepFor($execution, 'fetch')->output, 'an empty key-value field arrives as an object');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.example.com/data?api_key=k-123' && $request->header('X-Probe') === ['yes']);
    }

    public function test_a_waiting_plugin_step_runs_again_from_scratch_with_what_it_saved(): void
    {
        $this->installPlugin($this->workspace->organization, $this->probePlugin());
        $workflow = $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'pause' => '@test/probe:pause'],
            ['start->pause'],
        ), $this->workspace);

        $execution = $this->runWorkflow($workflow);
        $this->assertSame(StepStatus::Waiting, $this->stepFor($execution, 'pause')->status);

        $this->sweep();

        $this->assertSame(['resumed' => 'timer', 'saved' => ['saved' => 'before']], $this->stepFor($execution->refresh(), 'pause')->output);
        $this->assertSame(ExecutionStatus::Complete, $execution->status);
    }

    public function test_a_published_workflow_keeps_its_plugin_version_until_it_is_published_again(): void
    {
        Http::fake(['api.github.com/*' => Http::response(['id' => 1, 'number' => 1], 201, ['Content-Type' => 'application/json'])]);
        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(
            ['start' => 'core.manual_trigger', 'issue' => [self::CREATE_ISSUE, ['credential' => $this->token->id, 'owner' => 'acme', 'repo' => 'app', 'title' => 'Hi']]],
            ['start->issue'],
        )]);
        $published = app(Workflows::class)->publish($workflow);

        $this->assertSame(['@wag-run/example-github' => '0.1.0'], $published->plugin_versions);

        // Version 0.2.0 of the plugin changes the title it sends.
        $upgrade = storage_path('framework/testing/plugin-upgrade-'.uniqid());
        File::ensureDirectoryExists("{$upgrade}/dist");
        File::put("{$upgrade}/wag.json", str_replace('"version": "0.1.0"', '"version": "0.2.0"', File::get("{$this->exampleGitHubPlugin()}/wag.json")));
        File::put("{$upgrade}/dist/index.mjs", str_replace("        title,\n", "        title: `[v2] \${title}`,\n", File::get("{$this->exampleGitHubPlugin()}/dist/index.mjs")));
        $this->installPlugin($this->workspace->organization, $upgrade);
        File::deleteDirectory($upgrade);

        $this->runWorkflow($workflow->refresh());
        Http::assertSent(fn (Request $request) => $request->data()['title'] === 'Hi');

        $republished = app(Workflows::class)->publish($workflow->refresh());
        $this->runWorkflow($workflow->refresh());

        $this->assertSame(['@wag-run/example-github' => '0.2.0'], $republished->plugin_versions);
        Http::assertSent(fn (Request $request) => $request->data()['title'] === '[v2] Hi');
    }

    public function test_another_organization_cannot_use_a_plugin_it_did_not_install(): void
    {
        $elsewhere = Workspace::factory()->for(Organization::factory())->create();
        $workflow = $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'issue' => [self::CREATE_ISSUE, ['owner' => 'a', 'repo' => 'b', 'title' => 'c']]],
            ['start->issue'],
        ), $elsewhere);

        $execution = $this->runWorkflow($workflow);

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertStringContainsString(self::CREATE_ISSUE, $this->stepFor($execution, 'issue')->error['message']);
        $this->assertNotSame([], app(Workflows::class)->problems($workflow, $workflow->draft()));
        Http::assertNothingSent();
    }

    public function test_a_polling_trigger_starts_a_run_for_each_new_item_after_noting_where_the_list_is(): void
    {
        $issue = fn (int $number) => ['id' => $number, 'number' => $number, 'title' => "#{$number}", 'html_url' => '', 'state' => 'open', 'user' => null, 'created_at' => ''];
        Http::fake(['api.github.com/*' => Http::sequence()
            ->push([$issue(2), $issue(1)], 200, ['Content-Type' => 'application/json'])
            ->push([$issue(4), $issue(3), $issue(2), $issue(1)], 200, ['Content-Type' => 'application/json'])]);
        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(
            ['new' => ['@wag-run/example-github:new_issue', ['credential' => $this->token->id, 'owner' => 'acme', 'repo' => 'app']]],
        )]);
        app(Workflows::class)->publish($workflow);
        $trigger = WorkflowTrigger::query()->where('workflow_id', $workflow->id)->sole();

        PollTrigger::dispatchSync($trigger->id);
        $this->assertSame(0, Execution::query()->where('workflow_id', $workflow->id)->count());

        PollTrigger::dispatchSync($trigger->id);
        $this->assertSame([3, 4], Execution::query()->where('workflow_id', $workflow->id)->orderBy('id')->get()->map(fn (Execution $execution) => $execution->input['number'])->all());
        $this->assertSame(['cursor' => 4], $trigger->refresh()->state['memory']);
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://api.github.com/repos/acme/app/issues?') && $request->header('Authorization') === ['Bearer ghp_secret']);
    }
}
