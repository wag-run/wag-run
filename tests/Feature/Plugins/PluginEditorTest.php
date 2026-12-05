<?php

namespace Tests\Feature\Plugins;

use App\Engine\Editor\DataPicker;
use App\Engine\Graph\WorkflowGraph;
use App\Enums\WorkspaceRole;
use App\Models\Organization;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\InstallsPlugins;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

/**
 * A plugin's nodes, read from its manifest alone, in the editor like any
 * PHP node. Nothing here runs plugin code.
 */
class PluginEditorTest extends TestCase
{
    use InstallsPlugins, RefreshDatabase, RunsWorkflows;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPlugins();
        $this->workspace = Workspace::factory()->create();
        $this->installPlugin($this->workspace->organization, $this->exampleGitHubPlugin());
    }

    public function test_a_plugins_action_and_trigger_are_in_the_palette_of_its_organization_only(): void
    {
        $palette = fn (Workspace $workspace) => Livewire::actingAs(User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create())
            ->test('pages::workflows.edit', ['workspace' => $workspace, 'workflow' => Workflow::factory()->for($workspace)->create()])
            ->instance()
            ->palette();

        $types = collect($palette($this->workspace))->flatMap(fn (array $group) => array_column($group['items'] ?? [], 'type'))->all();
        $elsewhere = collect($palette(Workspace::factory()->for(Organization::factory())->create()))->flatMap(fn (array $group) => array_column($group['items'] ?? [], 'type'))->all();

        $this->assertContains('@wag-run/example-github:create_issue', $types);
        $this->assertNotContains('@wag-run/example-github:create_issue', $elsewhere);
    }

    public function test_the_data_picker_offers_a_plugin_nodes_outputs(): void
    {
        $graph = WorkflowGraph::fromArray($this->graph(
            ['start' => 'core.manual_trigger', 'issue' => '@wag-run/example-github:create_issue', 'after' => 'core.compose'],
            ['start->issue', 'issue->after'],
        ));

        $groups = app(DataPicker::class)->optionsFor($graph, 'after', $this->workspace);

        $this->assertSame(
            ['nodes.issue.output.id', 'nodes.issue.output.number', 'nodes.issue.output.title', 'nodes.issue.output.url', 'nodes.issue.output.state', 'nodes.issue.output.author', 'nodes.issue.output.created_at'],
            array_column(collect($groups)->firstWhere('label', 'issue')['items'], 'path'),
        );
    }

    public function test_a_plugins_credential_type_can_be_added_in_the_workspaces_of_its_organization(): void
    {
        $admin = User::factory()->memberOf($this->workspace, WorkspaceRole::Admin)->create();

        Livewire::actingAs($admin)
            ->test('pages::workspaces.credentials', ['workspace' => $this->workspace])
            ->call('create')
            ->set('type', '@wag-run/example-github:token')
            ->set('description', 'GitHub bot')
            ->set('config.token', 'ghp_new')
            ->call('save')
            ->assertHasNoErrors();

        $credential = $this->workspace->credentials()->sole();
        $this->assertSame('@wag-run/example-github:token', $credential->type);
        $this->assertSame(['ghp_new'], $credential->secretValues(), 'its secret field is redacted like any other');
    }
}
