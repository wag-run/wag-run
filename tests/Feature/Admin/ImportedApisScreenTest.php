<?php

namespace Tests\Feature\Admin;

use App\Engine\ImportedApis;
use App\Enums\WorkspaceRole;
use App\Models\ApiImport;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Support\HostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class ImportedApisScreenTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->admin = User::factory()->orgAdmin()->create();
    }

    private function page(): Testable
    {
        return Livewire::actingAs($this->admin)->test('pages::admin.third-party-nodes');
    }

    private function helpdesk(): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/OpenApi/helpdesk.yaml'));
    }

    public function test_an_org_admin_imports_a_file_and_chooses_which_operations_are_nodes(): void
    {
        $page = $this->page()
            ->call('startImport')
            ->set('importFile', UploadedFile::fake()->createWithContent('helpdesk.yaml', $this->helpdesk()))
            ->call('readImport')
            ->assertHasNoErrors()
            ->assertSet('apiName', 'Acme Helpdesk')
            ->assertSet('apiBaseUrl', 'https://eu.helpdesk.example.com/api')
            ->assertSet('apiOperations', ['list_tickets', 'create_ticket', 'get_ticket'])
            ->assertSeeHtml('data-test="import-warnings"')
            ->assertSee('An API token credential')
            ->set('apiName', 'Helpdesk')
            ->set('apiOperations', ['list_tickets', 'get_ticket'])
            ->call('saveImport')
            ->assertHasNoErrors();

        $import = ApiImport::sole();
        $this->assertSame(['Helpdesk', $this->organization()->id], [$import->name, $import->organization_id]);
        $this->assertSame(['list_tickets' => true, 'create_ticket' => false, 'get_ticket' => true], $import->operations()->orderBy('id')->pluck('enabled', 'key')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'api_import.imported']);
        $page->assertSee('Helpdesk')->assertSee('2 of 3 operations');
    }

    public function test_a_file_it_cannot_import_says_why_and_imports_nothing(): void
    {
        $this->page()
            ->set('importFile', UploadedFile::fake()->createWithContent('old.json', (string) file_get_contents(base_path('tests/Fixtures/OpenApi/swagger-2.json'))))
            ->call('readImport')
            ->assertHasErrors(['importFile']);

        $this->assertSame(0, ApiImport::count());
    }

    public function test_a_file_can_come_from_an_address_but_not_from_the_installs_own_network(): void
    {
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return $host === 'docs.example.com' ? ['93.184.215.14'] : parent::resolve($host);
            }
        });
        Http::fake(['docs.example.com/*' => Http::response($this->helpdesk())]);

        $this->page()
            ->set('importSource', 'url')
            ->set('importUrl', 'https://docs.example.com/openapi.yaml')
            ->call('readImport')
            ->assertHasNoErrors()
            ->assertSet('apiName', 'Acme Helpdesk');

        $this->page()
            ->set('importSource', 'url')
            ->set('importUrl', 'http://127.0.0.1/openapi.yaml')
            ->call('readImport')
            ->assertHasErrors(['importUrl']);
    }

    public function test_an_org_admin_edits_and_deletes_an_imported_api(): void
    {
        $import = app(ImportedApis::class)->import($this->organization(), $this->helpdesk())['import'];

        $this->page()
            ->call('editImport', $import->id)
            ->assertSet('apiOperations', ['list_tickets', 'create_ticket', 'get_ticket'])
            ->set('apiBaseUrl', 'https://us.helpdesk.example.com/api/')
            ->set('apiOperations', ['get_ticket'])
            ->call('saveEdit')
            ->assertHasNoErrors();

        $import->refresh();
        $this->assertSame('https://us.helpdesk.example.com/api', $import->base_url);
        $this->assertSame(['get_ticket'], $import->operations()->where('enabled', true)->pluck('key')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'api_import.updated']);

        $this->page()->call('deleteImport', $import->id);

        $this->assertSame(0, ApiImport::count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'api_import.deleted']);
    }

    public function test_only_org_admins_can_import_and_only_their_own_organizations_apis_are_listed(): void
    {
        $member = User::factory()->orgMember()->create();
        $this->actingAs($member)->get(route('admin.third-party-nodes'))->assertForbidden();
        Livewire::actingAs($member)->test('pages::admin.third-party-nodes')->call('startImport')->assertForbidden();

        $other = ApiImport::factory()->create(['name' => 'Someone else\'s API']);

        $this->page()->assertDontSee('Someone else\'s API');
        $this->page()->call('editImport', $other->id)->assertNotFound();
        $this->page()->call('deleteImport', $other->id)->assertNotFound();
        $this->assertSame(1, ApiImport::count());
    }

    public function test_offered_operations_are_in_the_palette_and_others_cannot_be_added_or_run(): void
    {
        $workspace = Workspace::factory()->create();
        $import = app(ImportedApis::class)->import($workspace->organization, $this->helpdesk(), enabled: ['list_tickets'])['import'];
        $user = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();
        $workflow = Workflow::factory()->for($workspace)->create(['draft_graph' => $this->graph(['start' => 'core.manual_trigger'])]);
        $editor = fn () => Livewire::actingAs($user)->test('pages::workflows.edit', ['workspace' => $workspace, 'workflow' => $workflow]);

        $this->assertSame(["api.{$import->slug}.list_tickets"], array_column($editor()->instance()->palette()['Acme Helpdesk']['items'], 'type'));
        $editor()->call('addNode', "api.{$import->slug}.create_ticket")->assertNotFound();
        $editor()->call('addNode', "api.{$import->slug}.list_tickets")->assertHasNoErrors();
        $this->assertContains("api.{$import->slug}.list_tickets", array_column($workflow->refresh()->draft_graph['nodes'], 'type'));

        $execution = $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'call' => ["api.{$import->slug}.create_ticket", []]],
            ['start->call'],
        ), $workspace));
        $this->assertSame(__('engine.imported_operation_disabled'), $this->stepFor($execution, 'call')->error['message']);
    }

    public function test_an_org_admin_offers_list_operations_as_triggers_with_where_their_list_and_item_ids_are(): void
    {
        $this->page()
            ->call('startImport')
            ->set('importFile', UploadedFile::fake()->createWithContent('helpdesk.yaml', $this->helpdesk()))
            ->call('readImport')
            ->assertSet('apiTriggers', [
                'list_tickets' => ['offered' => true, 'list_path' => '', 'id_path' => 'id'],
                'get_ticket' => ['offered' => false, 'list_path' => '', 'id_path' => ''],
            ])
            ->set('apiTriggers.get_ticket.offered', true)
            ->call('saveImport')
            ->assertHasErrors(['apiTriggers.get_ticket.id_path'])
            ->set('apiTriggers.get_ticket.offered', false)
            ->set('apiTriggers.list_tickets.id_path', 'subject')
            ->call('saveImport')
            ->assertHasNoErrors();

        $import = ApiImport::query()->sole();
        $operation = $import->operations()->where('key', 'list_tickets')->sole();
        $this->assertTrue($operation->trigger_enabled);
        $this->assertSame(['list_path' => '', 'id_path' => 'subject'], $operation->trigger);
        $this->assertFalse($import->operations()->where('key', 'get_ticket')->sole()->trigger_enabled);

        $this->page()
            ->call('editImport', $import->id)
            ->assertSet('apiTriggers.list_tickets', ['offered' => true, 'list_path' => '', 'id_path' => 'subject'])
            ->set('apiTriggers.list_tickets.offered', false)
            ->call('saveEdit')
            ->assertHasNoErrors();

        $this->assertFalse($operation->refresh()->trigger_enabled);
        $this->assertSame(['list_path' => '', 'id_path' => 'subject'], $operation->trigger, 'kept for when it is offered again');
    }

    public function test_offered_triggers_are_in_the_palette_under_triggers(): void
    {
        $workspace = Workspace::factory()->create();
        $import = app(ImportedApis::class)->import($workspace->organization, $this->helpdesk(), enabled: [])['import'];
        $user = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();
        $workflow = Workflow::factory()->for($workspace)->create(['draft_graph' => $this->graph(['start' => 'core.manual_trigger'])]);
        $palette = Livewire::actingAs($user)->test('pages::workflows.edit', ['workspace' => $workspace, 'workflow' => $workflow])->instance()->palette();

        $this->assertSame(["api.{$import->slug}.list_tickets.new_item"], array_column($palette['Triggers › Other apps › Acme Helpdesk']['items'], 'type'));
        $this->assertArrayNotHasKey('Acme Helpdesk', $palette, 'no operation is offered as an action');
    }
}
