<?php

namespace Tests\Feature\Admin;

use App\Credentials\CredentialTypeRegistry;
use App\Engine\NodePackages;
use App\Engine\NodeRegistry;
use App\Enums\ExecutionStatus;
use App\Enums\StepStatus;
use App\Enums\WorkspaceRole;
use App\Models\Credential;
use App\Models\Execution;
use App\Models\Organization;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Services\Workflows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\RunsWorkflows;
use Tests\Fixtures\Packages\Acme\AcmeServiceProvider;
use Tests\TestCase;

class ThirdPartyNodesTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    private const PACKAGE = 'acme/wag-nodes';

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->installPackage(approved: true);
        $this->workspace = Workspace::factory()->create();
    }

    /**
     * Install the fixture package, as one the app approves or as one the
     * install's operator added.
     */
    private function installPackage(bool $approved): void
    {
        $this->app->singleton(NodePackages::class, fn ($app) => new NodePackages(
            $app->make(NodeRegistry::class),
            $app->make(CredentialTypeRegistry::class),
            $approved ? [self::PACKAGE] : [],
        ));

        $this->app->register(AcmeServiceProvider::class, force: true);
    }

    private function turnOn(?Organization $organization = null): void
    {
        ($organization ?? $this->workspace->organization)->update(['enabled_node_packages' => [self::PACKAGE]]);
    }

    private function turnOff(): void
    {
        $this->workspace->organization->update(['enabled_node_packages' => []]);
    }

    /**
     * @return array<string, mixed>
     */
    private function pingGraph(): array
    {
        $credential = Credential::factory()->for($this->workspace)->create([
            'type' => 'acme_account',
            'config' => ['subdomain' => 'support', 'api_key' => 'secret-key'],
        ]);

        return $this->graph(
            ['start' => 'core.manual_trigger', 'ping' => ['acme.ping', ['credential' => $credential->id]]],
            ['start->ping'],
        );
    }

    public function test_the_page_lists_an_approved_package_as_off_to_org_admins_only(): void
    {
        $this->actingAs(User::factory()->orgAdmin()->create())->get(route('admin.third-party-nodes'))
            ->assertOk()
            ->assertSeeInOrder(['data-test="approved-packages"', 'Acme helpdesk', self::PACKAGE, 'Nodes for the Acme helpdesk.', 'Ping', 'Tick', 'Acme account', 'data-test="turn-on"'], false)
            ->assertDontSee('data-test="manual-packages"', false);

        $this->actingAs(User::factory()->orgMember()->create())->get(route('admin.third-party-nodes'))->assertForbidden();
    }

    public function test_an_org_admin_turns_a_package_on_and_off_and_each_change_is_audited(): void
    {
        $page = Livewire::actingAs(User::factory()->orgAdmin()->create())->test('pages::admin.third-party-nodes');

        $page->call('turnOn', self::PACKAGE)->assertSeeHtml('data-test="turn-off"');
        $this->assertSame([self::PACKAGE], $this->organization()->enabled_node_packages);
        $this->assertDatabaseHas('audit_logs', ['action' => 'organization.node_package_enabled']);

        $page->call('turnOff', self::PACKAGE)->assertSeeHtml('data-test="turn-on"');
        $this->assertSame([], $this->organization()->enabled_node_packages);
        $this->assertDatabaseHas('audit_logs', ['action' => 'organization.node_package_disabled']);
    }

    public function test_the_page_counts_the_workflows_that_use_a_package(): void
    {
        $this->turnOn();
        Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->pingGraph()]);
        Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(['start' => 'core.manual_trigger'])]);
        $admin = User::factory()->orgAdmin()->create();

        $packages = Livewire::actingAs($admin)->test('pages::admin.third-party-nodes')->instance()->packages();

        $this->assertSame(1, $packages['approved'][0]['workflows']);
    }

    public function test_a_packages_nodes_and_credential_types_are_offered_only_where_it_is_on(): void
    {
        $user = User::factory()->memberOf($this->workspace, WorkspaceRole::Admin)->create();
        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(['start' => 'core.manual_trigger'])]);
        $editor = fn () => Livewire::actingAs($user)->test('pages::workflows.edit', ['workspace' => $this->workspace, 'workflow' => $workflow]);
        $credentialTypes = fn () => array_keys(Livewire::actingAs($user)->test('pages::workspaces.credentials', ['workspace' => $this->workspace])->instance()->types());

        $this->assertArrayNotHasKey('Acme', $editor()->instance()->palette());
        $this->assertNotContains('acme_account', $credentialTypes());
        $editor()->call('addNode', 'acme.ping')->assertNotFound();

        $this->turnOn();

        $this->assertSame(['acme.ping'], array_column($editor()->instance()->palette()['Acme']['items'], 'type'));
        $this->assertContains('acme_account', $credentialTypes());
    }

    public function test_turning_a_package_on_in_one_organization_leaves_another_without_it(): void
    {
        $other = Organization::factory()->create();
        $this->turnOn($other);
        $packages = $this->app->make(NodePackages::class);

        $this->assertTrue($packages->offersNode('acme.ping', $other));
        $this->assertFalse($packages->offersNode('acme.ping', $this->workspace->organization));
        $this->assertTrue($packages->offersNode('core.http_request', $this->workspace->organization));
    }

    public function test_a_workflow_that_uses_a_turned_off_package_cannot_be_published(): void
    {
        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->pingGraph()]);

        try {
            $this->app->make(Workflows::class)->publish($workflow);
            $this->fail('Publishing should have been refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString(self::PACKAGE, implode(' ', $e->errors()['graph']));
        }

        $this->turnOn();
        $this->app->make(Workflows::class)->publish($workflow->fresh());

        $this->assertNotNull($workflow->refresh()->published_version_id);
    }

    public function test_a_published_step_from_a_turned_off_package_fails_without_a_retry(): void
    {
        $this->turnOn();
        $workflow = $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'ping' => ['acme.ping', ['credential' => 'none'], ['max_retries' => 3]]],
            ['start->ping'],
        ), $this->workspace);
        $this->turnOff();

        $execution = $this->runWorkflow($workflow);
        $step = $this->stepFor($execution, 'ping');

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertSame(StepStatus::Failed, $step->status);
        $this->assertStringContainsString(self::PACKAGE, $step->error['message']);
        $this->assertSame(1, $execution->steps()->where('node_id', 'ping')->count());
    }

    public function test_a_turned_off_packages_polling_trigger_starts_no_runs_until_it_is_on_again(): void
    {
        $this->turnOn();
        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(['on' => 'acme.tick'])]);
        $this->app->make(Workflows::class)->publish($workflow);
        $poll = function (): void {
            $this->travel(5)->minutes();
            $this->artisan('workflows:poll-triggers')->assertSuccessful();
        };

        $this->turnOff();
        $poll();
        $this->assertSame(0, Execution::query()->count());

        $this->turnOn();
        $poll();
        $this->assertSame(1, Execution::query()->count());
    }

    public function test_a_manually_installed_package_is_always_on_and_has_no_switch(): void
    {
        $this->installPackage(approved: false);
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)->get(route('admin.third-party-nodes'))
            ->assertOk()
            ->assertSeeInOrder(['data-test="manual-packages"', 'Acme helpdesk', __('admin.third_party_nodes.always_on')], false)
            ->assertDontSee('data-test="turn-on"', false)
            ->assertDontSee('data-test="turn-off"', false);

        $this->assertTrue($this->app->make(NodePackages::class)->offersNode('acme.ping', $this->organization()));
        Livewire::actingAs($admin)->test('pages::admin.third-party-nodes')->call('turnOff', self::PACKAGE)->assertNotFound();
    }
}
