<?php

namespace Tests\Feature\Admin;

use App\Credentials\CredentialType;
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
use Tests\Fixtures\Packages\GroupedPackage;
use Tests\Fixtures\Packages\NamedPackage;
use Tests\TestCase;

class AvailableNodesTest extends TestCase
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
    private function installPackage(bool $approved, bool $inDevelopment = false): void
    {
        $this->app->singleton(NodePackages::class, fn ($app) => new NodePackages(
            $app->make(NodeRegistry::class),
            $app->make(CredentialTypeRegistry::class),
            $approved ? [self::PACKAGE] : [],
            $inDevelopment ? [self::PACKAGE] : [],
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
        $this->actingAs(User::factory()->orgAdmin()->create())->get(route('admin.available-nodes'))
            ->assertOk()
            ->assertSeeInOrder(['data-test="packages"', 'Acme helpdesk', self::PACKAGE, 'Nodes for the Acme helpdesk.', 'Ping', 'Tick', 'Acme account', 'data-test="package-switch"'], false)
            ->assertDontSee('data-test="manually-installed"', false);

        $this->assertFalse(Livewire::test('pages::admin.available-nodes')->instance()->packages()->items()[0]['enabled']);

        $this->actingAs(User::factory()->orgMember()->create())->get(route('admin.available-nodes'))->assertForbidden();
    }

    public function test_the_pages_old_address_redirects_to_it(): void
    {
        $this->actingAs(User::factory()->orgAdmin()->create())->get('/admin/third-party-nodes')
            ->assertStatus(301)
            ->assertRedirect(route('admin.available-nodes'));
    }

    public function test_an_org_admin_turns_a_package_on_and_off_and_each_change_is_audited(): void
    {
        $page = Livewire::actingAs(User::factory()->orgAdmin()->create())->test('pages::admin.available-nodes');

        $page->call('turnOn', self::PACKAGE);
        $this->assertTrue($page->instance()->packages()->items()[0]['enabled']);
        $this->assertSame([self::PACKAGE], $this->organization()->enabled_node_packages);
        $this->assertDatabaseHas('audit_logs', ['action' => 'organization.node_package_enabled']);

        $page->call('turnOff', self::PACKAGE);
        $this->assertFalse($page->instance()->packages()->items()[0]['enabled']);
        $this->assertSame([], $this->organization()->enabled_node_packages);
        $this->assertDatabaseHas('audit_logs', ['action' => 'organization.node_package_disabled']);
    }

    public function test_the_page_links_to_the_workflows_that_use_a_package(): void
    {
        $this->turnOn();
        $using = Workflow::factory()->for($this->workspace)->create(['name' => 'Close stale tickets', 'draft_graph' => $this->pingGraph()]);
        Workflow::factory()->for($this->workspace)->create(['name' => 'Unrelated', 'draft_graph' => $this->graph(['start' => 'core.manual_trigger'])]);

        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)->get(route('admin.available-nodes'))
            ->assertOk()
            ->assertSeeInOrder(['data-test="package-usage"', '1 workflow', route('workspaces.workflows.edit', [$this->workspace, $using]), 'Close stale tickets'], false)
            ->assertDontSee('Unrelated');

        // An org admin can follow the link without being a member of the workspace.
        $this->assertFalse($admin->workspaces()->whereKey($this->workspace)->exists());
        $this->actingAs($admin)->get(route('workspaces.workflows.edit', [$this->workspace, $using]))->assertOk();
    }

    /**
     * Add packages that have no nodes: approved ones named in $approved,
     * the rest manually installed.
     *
     * @param  array<string, string>  $labels  package name => label
     * @param  list<string>  $approved
     */
    private function installNamedPackages(array $labels, array $approved): void
    {
        $this->app->singleton(NodePackages::class, fn ($app) => new NodePackages(
            $app->make(NodeRegistry::class),
            $app->make(CredentialTypeRegistry::class),
            $approved,
            [],
        ));

        foreach ($labels as $name => $label) {
            $this->app->make(NodePackages::class)->add(new NamedPackage($this->app, $name, $label));
        }
    }

    public function test_packages_that_are_on_come_first_whatever_the_sort_order(): void
    {
        $this->installNamedPackages(
            ['a/alpha' => 'Alpha', 'b/bravo' => 'Bravo', 'c/charlie' => 'Charlie', 'd/delta' => 'Delta'],
            approved: ['a/alpha', 'b/bravo', 'c/charlie'],
        );
        $this->organization()->update(['enabled_node_packages' => ['c/charlie']]);
        $page = Livewire::actingAs(User::factory()->orgAdmin()->create())->test('pages::admin.available-nodes');
        $labels = fn () => array_column($page->instance()->packages()->items(), 'label');

        $this->assertSame(['Charlie', 'Delta', 'Alpha', 'Bravo'], $labels());

        $page->call('sort', 'label');

        $this->assertSame(['Delta', 'Charlie', 'Bravo', 'Alpha'], $labels());
    }

    public function test_packages_can_be_searched_and_filtered_by_status_and_source(): void
    {
        $this->installNamedPackages(
            ['a/alpha' => 'Alpha', 'b/bravo' => 'Bravo', 'd/delta' => 'Delta'],
            approved: ['a/alpha', 'b/bravo'],
        );
        $this->organization()->update(['enabled_node_packages' => ['b/bravo']]);
        $page = Livewire::actingAs(User::factory()->orgAdmin()->create())->test('pages::admin.available-nodes');
        $labels = fn () => array_column($page->instance()->packages()->items(), 'label');

        $this->assertSame(['Bravo'], $labels($page->set('search', 'b/BRA')));
        $this->assertSame(['Bravo', 'Delta'], $labels($page->set('search', '')->set('status', 'enabled')));
        $this->assertSame(['Alpha'], $labels($page->set('status', 'disabled')));
        $this->assertSame(['Delta'], $labels($page->set('status', '')->set('source', 'manual')));
        $this->assertSame(['Bravo', 'Alpha'], $labels($page->set('source', 'approved')));
        $page->set('search', 'nothing like this')->assertSee(__('admin.available_nodes.no_matching_packages'));
    }

    public function test_the_list_is_paginated(): void
    {
        $labels = [];
        foreach (range(1, 17) as $number) {
            $labels[sprintf('acme/package-%02d', $number)] = sprintf('Package %02d', $number);
        }
        $this->installNamedPackages($labels, approved: array_keys($labels));
        $page = Livewire::actingAs(User::factory()->orgAdmin()->create())->test('pages::admin.available-nodes');

        $this->assertCount(15, $page->instance()->packages()->items());
        $this->assertSame(17, $page->instance()->packages()->total());
        $this->assertSame(['Package 16', 'Package 17'], array_column($page->call('nextPage')->instance()->packages()->items(), 'label'));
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

    public function test_a_manually_installed_package_is_badged_always_on_and_cannot_be_switched(): void
    {
        $this->installPackage(approved: false);
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)->get(route('admin.available-nodes'))
            ->assertOk()
            ->assertSeeInOrder(['Acme helpdesk', 'data-test="manually-installed"', 'disabled'], false);

        $this->assertTrue($this->app->make(NodePackages::class)->offersNode('acme.ping', $this->organization()));
        Livewire::actingAs($admin)->test('pages::admin.available-nodes')->call('turnOff', self::PACKAGE)->assertNotFound();
    }

    public function test_a_package_installed_from_a_local_folder_is_badged_as_in_development(): void
    {
        $this->installPackage(approved: false, inDevelopment: true);
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)->get(route('admin.available-nodes'))
            ->assertOk()
            ->assertSeeInOrder(['Acme helpdesk', 'data-test="in-development"', 'disabled'], false)
            ->assertDontSee('data-test="manually-installed"', false);

        $page = Livewire::actingAs($admin)->test('pages::admin.available-nodes');
        $this->assertCount(1, $page->set('source', 'development')->instance()->packages()->items());
        $this->assertCount(0, $page->set('source', 'manual')->instance()->packages()->items());
    }

    public function test_composer_says_which_packages_were_installed_from_a_local_folder(): void
    {
        $packages = new NodePackages($this->app->make(NodeRegistry::class), $this->app->make(CredentialTypeRegistry::class));

        $this->assertFalse($packages->isInDevelopment('laravel/framework'));
    }

    public function test_groups_in_one_composer_package_are_listed_and_enabled_on_their_own(): void
    {
        $this->app->singleton(NodePackages::class, fn ($app) => new NodePackages(
            $app->make(NodeRegistry::class),
            $app->make(CredentialTypeRegistry::class),
            ['acme/suite'],
            [],
        ));
        $packages = $this->app->make(NodePackages::class);
        $packages->add(new GroupedPackage($this->app, 'tickets', 'Tickets'));
        $packages->add(new GroupedPackage($this->app, 'billing', 'Billing'));
        $admin = User::factory()->orgAdmin()->create();

        $this->assertSame(['acme/suite/tickets', 'acme/suite/billing'], array_keys($packages->approved()));

        $page = Livewire::actingAs($admin)->test('pages::admin.available-nodes')->call('turnOn', 'acme/suite/tickets');

        $this->assertSame(['acme/suite/tickets'], $this->organization()->enabled_node_packages);
        $rows = array_column($page->instance()->packages()->items(), null, 'label');
        $this->assertTrue($rows['Tickets']['enabled']);
        $this->assertFalse($rows['Billing']['enabled']);
        $this->assertSame('acme/suite', $rows['Billing']['composer']);
        $page->assertSee('acme/suite');
    }

    public function test_the_adds_column_names_five_and_counts_the_rest(): void
    {
        $this->installNamedPackages(['a/alpha' => 'Alpha'], approved: ['a/alpha']);
        $page = Livewire::actingAs(User::factory()->orgAdmin()->create())->test('pages::admin.available-nodes');

        // The fixture Acme package adds three things: Ping, Tick, and the Acme account.
        $page->assertDontSeeHtml('data-test="package-adds-more"');

        $this->app->make(NodePackages::class)->add(new class($this->app) extends NamedPackage
        {
            public function __construct($app)
            {
                parent::__construct($app, 'b/bravo', 'Bravo');
            }

            public function credentialTypes(): array
            {
                return array_map(fn (string $key) => new class($key) extends CredentialType
                {
                    public function __construct(private string $name) {}

                    public function key(): string
                    {
                        return "bravo_{$this->name}";
                    }

                    public function label(): string
                    {
                        return "Bravo {$this->name}";
                    }

                    public function description(): string
                    {
                        return '';
                    }

                    public function fields(): array
                    {
                        return [];
                    }
                }, ['one', 'two', 'three', 'four', 'five', 'six', 'seven']);
            }
        });

        Livewire::actingAs(User::factory()->orgAdmin()->create())->test('pages::admin.available-nodes')
            ->assertSeeInOrder(['Bravo one', 'Bravo five', 'and 2 more…', 'Bravo six', 'Bravo seven'])
            ->assertSeeHtml('data-test="package-adds-more"');
    }
}
