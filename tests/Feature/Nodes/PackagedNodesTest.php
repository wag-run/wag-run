<?php

namespace Tests\Feature\Nodes;

use App\Credentials\CredentialTypeRegistry;
use App\Engine\NodeRegistry;
use App\Enums\ExecutionStatus;
use App\Enums\WorkspaceRole;
use App\Models\Credential;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EditsWorkflows;
use Tests\Concerns\RunsWorkflows;
use Tests\Fixtures\Packages\Acme\AcmeServiceProvider;
use Tests\TestCase;

/**
 * Nodes that live outside the app, as a Composer package's would, and
 * reach it only through the package's service provider.
 */
class PackagedNodesTest extends TestCase
{
    use EditsWorkflows, RefreshDatabase, RunsWorkflows;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->register(AcmeServiceProvider::class);
    }

    public function test_a_packages_node_runs_with_the_packages_credential_type(): void
    {
        $workspace = Workspace::factory()->create();
        $credential = Credential::factory()->for($workspace)->create([
            'type' => 'acme_account',
            'config' => ['subdomain' => 'support', 'api_key' => 'secret-key'],
        ]);

        $workflow = $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'ping' => ['acme.ping', ['credential' => $credential->id]]],
            ['start->ping'],
        ), $workspace);

        $execution = $this->runWorkflow($workflow);

        $this->assertSame(ExecutionStatus::Complete, $execution->status);
        $this->assertSame('support', $this->stepFor($execution, 'ping')->output['subdomain']);
    }

    public function test_a_packages_node_and_credential_type_are_offered_in_the_app(): void
    {
        $workspace = Workspace::factory()->create();
        $user = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();
        $workflow = Workflow::factory()->for($workspace)->create(['draft_graph' => $this->graph(['start' => 'core.manual_trigger'])]);

        $this->openEditor($user, $workflow)->assertOk();

        $this->assertSame(['acme.ping'], array_column($this->paletteFolder($workflow, 'Acme')['items'], 'type'));
        $this->assertTrue($this->app->make(CredentialTypeRegistry::class)->has('acme_account'));
    }

    public function test_the_app_knows_which_package_a_node_and_a_credential_type_came_from(): void
    {
        $nodes = $this->app->make(NodeRegistry::class);
        $credentialTypes = $this->app->make(CredentialTypeRegistry::class);

        $this->assertSame('acme/wag-nodes', $nodes->packageOf('acme.ping'));
        $this->assertSame('acme/wag-nodes', $credentialTypes->packageOf('acme_account'));
        $this->assertNull($nodes->packageOf('core.http_request'));
        $this->assertNull($credentialTypes->packageOf('api_token'));
    }

    /**
     * The palette folder the editor lists under $key, such as "Acme" or "Triggers › Acme".
     *
     * @return array<string, mixed>|null
     */
    private function paletteFolder(Workflow $workflow, string $key): ?array
    {
        return collect($this->editorProps($workflow, 'palette'))->firstWhere('key', $key);
    }
}
