<?php

namespace Tests\Feature\Nodes;

use App\Credentials\CredentialTypeRegistry;
use App\Enums\ExecutionStatus;
use App\Enums\WorkspaceRole;
use App\Models\Credential;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\RunsWorkflows;
use Tests\Fixtures\Packages\Acme\AcmeServiceProvider;
use Tests\TestCase;

/**
 * Nodes that live outside the app, as a Composer package's would, and
 * reach it only through the package's service provider.
 */
class PackagedNodesTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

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

        $palette = Livewire::actingAs($user)
            ->test('pages::workflows.edit', ['workspace' => $workspace, 'workflow' => $workflow])
            ->instance()
            ->palette();

        $this->assertSame(['acme.ping'], array_column($palette['Acme']['items'], 'type'));
        $this->assertTrue($this->app->make(CredentialTypeRegistry::class)->has('acme_account'));
    }
}
