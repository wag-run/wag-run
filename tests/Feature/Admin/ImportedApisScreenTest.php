<?php

namespace Tests\Feature\Admin;

use App\Engine\ImportedApis;
use App\Enums\WorkspaceRole;
use App\Models\ApiImport;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Tests\Concerns\EditsWorkflows;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class ImportedApisScreenTest extends TestCase
{
    use EditsWorkflows, RefreshDatabase, RunsWorkflows;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->admin = User::factory()->orgAdmin()->create();
    }

    /**
     * Read a file in the import dialog, as the dialog does.
     *
     * @param  array<string, mixed>  $extra
     */
    private function readFile(string $name, string $content, array $extra = []): TestResponse
    {
        return $this->actingAs($this->admin)->postJson(route('admin.custom-nodes.read'), [
            'importFile' => UploadedFile::fake()->createWithContent($name, $content),
            ...$extra,
        ]);
    }

    private function helpdesk(): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/OpenApi/helpdesk.yaml'));
    }

    public function test_an_org_admin_imports_a_file_and_chooses_which_actions_are_nodes(): void
    {
        $read = $this->readFile('helpdesk.yaml', $this->helpdesk())
            ->assertOk()
            ->assertJsonPath('apiName', 'Acme Helpdesk')
            ->assertJsonPath('apiBaseUrl', 'https://eu.helpdesk.example.com/api')
            ->assertJsonPath('apiActions', ['list_tickets', 'create_ticket', 'get_ticket'])
            ->assertJsonPath('preview.auth', __('admin.custom_nodes.auth_api_token'))
            ->assertJsonPath('preview.name', 'Acme Helpdesk');
        $this->assertNotEmpty($read->json('preview.warnings'));

        $this->actingAs($this->admin)->post(route('admin.custom-nodes.store'), [
            'importKey' => $read->json('importKey'),
            'apiName' => 'Helpdesk',
            'apiBaseUrl' => $read->json('apiBaseUrl'),
            'apiActions' => ['list_tickets', 'get_ticket'],
            'apiTriggers' => $read->json('apiTriggers'),
        ])->assertSessionHasNoErrors();

        $import = ApiImport::sole();
        $this->assertSame(['Helpdesk', $this->organization()->id], [$import->name, $import->organization_id]);
        $this->assertSame(['list_tickets' => true, 'create_ticket' => false, 'get_ticket' => true], $import->actions()->orderBy('id')->pluck('enabled', 'key')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'api_import.imported']);

        $this->actingAs($this->admin)->get(route('admin.custom-nodes'))->assertInertia(fn (Assert $page) => $page
            ->where('imports.0.name', 'Helpdesk')
            ->where('imports.0.actions', 2)
            ->where('imports.0.total', 3));
    }

    public function test_a_file_it_cannot_import_says_why_and_imports_nothing(): void
    {
        $this->readFile('old.json', (string) file_get_contents(base_path('tests/Fixtures/OpenApi/swagger-2.json')))
            ->assertJsonValidationErrors(['importFile']);

        $this->assertSame(0, ApiImport::count());
    }

    public function test_an_org_admin_edits_and_deletes_an_imported_api(): void
    {
        $import = app(ImportedApis::class)->import($this->organization(), $this->helpdesk())['import'];

        $this->actingAs($this->admin)->get(route('admin.custom-nodes'))->assertInertia(fn (Assert $page) => $page
            ->where('imports.0.edit.apiActions', ['list_tickets', 'create_ticket', 'get_ticket']));

        $this->actingAs($this->admin)->put(route('admin.custom-nodes.update', $import->id), [
            'apiName' => $import->name,
            'apiBaseUrl' => 'https://us.helpdesk.example.com/api/',
            'apiActions' => ['get_ticket'],
        ])->assertSessionHasNoErrors();

        $import->refresh();
        $this->assertSame('https://us.helpdesk.example.com/api', $import->base_url);
        $this->assertSame(['get_ticket'], $import->actions()->where('enabled', true)->pluck('key')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'api_import.updated']);

        $this->actingAs($this->admin)->delete(route('admin.custom-nodes.destroy', $import->id));

        $this->assertSame(0, ApiImport::count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'api_import.deleted']);
    }

    public function test_only_org_admins_can_import_and_only_their_own_organizations_apis_are_listed(): void
    {
        $member = User::factory()->orgMember()->create();
        $this->actingAs($member)->get(route('admin.custom-nodes'))->assertForbidden();
        $this->actingAs($member)->post(route('admin.custom-nodes.read'), ['importFile' => UploadedFile::fake()->createWithContent('helpdesk.yaml', $this->helpdesk())])->assertForbidden();

        $other = ApiImport::factory()->create(['name' => 'Someone else\'s API']);

        $this->actingAs($this->admin)->get(route('admin.custom-nodes'))->assertInertia(fn (Assert $page) => $page->has('imports', 0));
        $this->actingAs($this->admin)->put(route('admin.custom-nodes.update', $other->id), ['apiName' => 'Mine', 'apiBaseUrl' => 'https://example.com'])->assertNotFound();
        $this->actingAs($this->admin)->delete(route('admin.custom-nodes.destroy', $other->id))->assertNotFound();
        $this->assertSame(1, ApiImport::count());
    }

    public function test_offered_actions_are_in_the_palette_and_others_cannot_be_added_or_run(): void
    {
        $workspace = Workspace::factory()->create();
        $import = app(ImportedApis::class)->import($workspace->organization, $this->helpdesk(), enabled: ['list_tickets'])['import'];
        $user = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();
        $workflow = Workflow::factory()->for($workspace)->create(['draft_graph' => $this->graph(['start' => 'core.manual_trigger'])]);
        $this->openEditor($user, $workflow);

        $this->assertSame(["api.{$import->slug}.list_tickets"], array_column($this->paletteFolder($workflow, 'Acme Helpdesk')['items'], 'type'));
        $this->post($this->editorRoute('add', $workflow), ['type' => "api.{$import->slug}.create_ticket"])->assertNotFound();
        $this->post($this->editorRoute('add', $workflow), ['type' => "api.{$import->slug}.list_tickets"])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertContains("api.{$import->slug}.list_tickets", array_column($workflow->refresh()->draft_graph['nodes'], 'type'));

        $execution = $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'call' => ["api.{$import->slug}.create_ticket", []]],
            ['start->call'],
        ), $workspace));
        $this->assertSame(__('engine.imported_action_disabled'), $this->stepFor($execution, 'call')->error['message']);
    }

    public function test_an_org_admin_offers_list_actions_as_triggers_with_where_their_list_and_item_ids_are(): void
    {
        $read = $this->readFile('helpdesk.yaml', $this->helpdesk())
            ->assertJsonPath('apiTriggers', [
                'list_tickets' => ['offered' => true, 'list_path' => '', 'id_path' => 'id'],
                'get_ticket' => ['offered' => false, 'list_path' => '', 'id_path' => ''],
            ]);
        $this->assertNotEmpty($read->json('apiTriggers'));

        $import = [
            'importKey' => $read->json('importKey'),
            'apiName' => $read->json('apiName'),
            'apiBaseUrl' => $read->json('apiBaseUrl'),
            'apiActions' => $read->json('apiActions'),
        ];
        $triggers = $read->json('apiTriggers');

        $this->actingAs($this->admin)->post(route('admin.custom-nodes.store'), [...$import, 'apiTriggers' => [...$triggers, 'get_ticket' => [...$triggers['get_ticket'], 'offered' => true]]])
            ->assertSessionHasErrors(['apiTriggers.get_ticket.id_path' => __('admin.custom_nodes.trigger_needs_item_id')]);
        $this->assertSame(0, ApiImport::count());

        $triggers['list_tickets']['id_path'] = 'subject';
        $this->actingAs($this->admin)->post(route('admin.custom-nodes.store'), [...$import, 'apiTriggers' => $triggers])->assertSessionHasNoErrors();

        $import = ApiImport::query()->sole();
        $action = $import->actions()->where('key', 'list_tickets')->sole();
        $this->assertTrue($action->trigger_enabled);
        $this->assertSame(['list_path' => '', 'id_path' => 'subject'], $action->trigger);
        $this->assertFalse($import->actions()->where('key', 'get_ticket')->sole()->trigger_enabled);

        $this->actingAs($this->admin)->get(route('admin.custom-nodes'))->assertInertia(fn (Assert $page) => $page
            ->where('imports.0.edit.apiTriggers.list_tickets', ['offered' => true, 'list_path' => '', 'id_path' => 'subject']));

        $this->actingAs($this->admin)->put(route('admin.custom-nodes.update', $import->id), [
            'apiName' => $import->name,
            'apiBaseUrl' => $import->base_url,
            'apiActions' => ['list_tickets', 'create_ticket', 'get_ticket'],
            'apiTriggers' => ['list_tickets' => ['offered' => false, 'list_path' => '', 'id_path' => 'subject']],
        ])->assertSessionHasNoErrors();

        $this->assertFalse($action->refresh()->trigger_enabled);
        $this->assertSame(['list_path' => '', 'id_path' => 'subject'], $action->trigger, 'kept for when it is offered again');
    }

    public function test_offered_triggers_are_in_the_palette_under_triggers(): void
    {
        $workspace = Workspace::factory()->create();
        $import = app(ImportedApis::class)->import($workspace->organization, $this->helpdesk(), enabled: [])['import'];
        $user = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();
        $workflow = Workflow::factory()->for($workspace)->create(['draft_graph' => $this->graph(['start' => 'core.manual_trigger'])]);
        $this->openEditor($user, $workflow);

        $this->assertSame(["api.{$import->slug}.list_tickets.new_item"], array_column($this->paletteFolder($workflow, 'Triggers › Acme Helpdesk')['items'], 'type'));
        $this->assertNull($this->paletteFolder($workflow, 'Acme Helpdesk'), 'no action is offered as a node');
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
