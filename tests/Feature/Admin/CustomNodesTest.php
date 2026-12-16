<?php

namespace Tests\Feature\Admin;

use App\Enums\ExecutionStatus;
use App\Enums\WorkspaceRole;
use App\Models\Credential;
use App\Models\Execution;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Services\Workflows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\EditsWorkflows;
use Tests\Concerns\RunsWorkflows;
use Tests\Fixtures\Packages\Acme\AcmeServiceProvider;
use Tests\TestCase;

/**
 * The Custom nodes page, and node packages: every installed package's
 * nodes and credential types are on for every organization, with nothing
 * to turn on.
 */
class CustomNodesTest extends TestCase
{
    use EditsWorkflows, RefreshDatabase, RunsWorkflows;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->register(AcmeServiceProvider::class, force: true);
        $this->workspace = Workspace::factory()->create();
    }

    public function test_org_admins_see_imported_apis_and_no_list_of_packages_to_switch(): void
    {
        $this->actingAs(User::factory()->orgAdmin()->create())->get(route('admin.custom-nodes'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/custom-nodes')
                ->where('title', __('admin.custom_nodes.title'))
                ->has('imports', 0)
                ->missing('packages'));

        $this->actingAs(User::factory()->orgMember()->create())->get(route('admin.custom-nodes'))->assertForbidden();
    }

    public function test_a_packages_nodes_and_credential_types_are_offered_without_turning_it_on(): void
    {
        $user = User::factory()->memberOf($this->workspace, WorkspaceRole::Admin)->create();
        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(['start' => 'core.manual_trigger'])]);

        $this->openEditor($user, $workflow);
        $credentialTypes = [];
        $this->actingAs($user)->get(route('workspaces.credentials', $this->workspace))
            ->assertInertia(function (Assert $page) use (&$credentialTypes) {
                $credentialTypes = $page->toArray()['props']['creatableTypes'];
            });

        $this->assertSame(['acme.ping'], array_column($this->paletteFolder($workflow, 'Acme')['items'], 'type'));
        $this->assertContains('acme_account', $credentialTypes);
        $this->post($this->editorRoute('add', $workflow), ['type' => 'acme.ping'])->assertSessionHasNoErrors()->assertRedirect($this->editorUrl($workflow, 'ping'));
    }

    public function test_a_workflow_with_a_packages_node_publishes_and_runs(): void
    {
        $credential = Credential::factory()->for($this->workspace)->create(['type' => 'acme_account', 'config' => ['subdomain' => 'support', 'api_key' => 'secret-key']]);
        $workflow = $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'ping' => ['acme.ping', ['credential' => $credential->id]]],
            ['start->ping'],
        ), $this->workspace);

        $execution = $this->runWorkflow($workflow);

        $this->assertSame(ExecutionStatus::Complete, $execution->status);
        $this->assertSame(['subdomain' => 'support'], $this->stepFor($execution, 'ping')->output);
    }

    public function test_a_packages_polling_trigger_starts_runs(): void
    {
        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(['on' => 'acme.tick'])]);
        $this->app->make(Workflows::class)->publish($workflow);

        $this->travel(5)->minutes();
        $this->artisan('workflows:poll-triggers')->assertSuccessful();

        $this->assertSame(1, Execution::query()->count());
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
