<?php

namespace Tests\Feature\Imports;

use App\Engine\ImportedApis;
use App\Enums\ExecutionStatus;
use App\Models\ApiImport;
use App\Models\Credential;
use App\Models\User;
use App\Models\Workspace;
use App\Support\HostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class ReimportTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    private Workspace $workspace;

    private ApiImport $import;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->workspace = Workspace::factory()->create();
        $this->import = app(ImportedApis::class)->import($this->workspace->organization, $this->fixture('helpdesk.yaml'), enabled: ['list_tickets', 'get_ticket'])['import'];
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(base_path("tests/Fixtures/OpenApi/{$name}"));
    }

    /**
     * @return array<string, array{enabled: bool, removed_upstream: bool, path: string}>
     */
    private function actions(): array
    {
        return $this->import->actions()->orderBy('id')->get()
            ->mapWithKeys(fn ($action) => [$action->key => ['enabled' => $action->enabled, 'removed_upstream' => $action->removed_upstream, 'path' => $action->path]])
            ->all();
    }

    public function test_a_newer_file_updates_actions_by_key_adds_new_ones_unoffered_and_keeps_removed_ones(): void
    {
        $this->import->update(['name' => 'Our helpdesk', 'base_url' => 'https://us.helpdesk.example.com/api']);

        $changes = app(ImportedApis::class)->reimport($this->import, $this->fixture('helpdesk-v2.yaml'));

        $this->assertSame(['added' => ['close_ticket'], 'updated' => ['list_tickets', 'create_ticket'], 'removed' => ['get_ticket']], array_intersect_key($changes, array_flip(['added', 'updated', 'removed'])));
        $this->assertSame([
            'list_tickets' => ['enabled' => true, 'removed_upstream' => false, 'path' => '/v2/tickets'],
            'create_ticket' => ['enabled' => false, 'removed_upstream' => false, 'path' => '/v2/tickets'],
            'get_ticket' => ['enabled' => true, 'removed_upstream' => true, 'path' => '/tickets/{id}'],
            'close_ticket' => ['enabled' => false, 'removed_upstream' => false, 'path' => '/tickets/{id}/close'],
        ], $this->actions());
        $this->assertContains('category', array_column($this->import->actions()->where('key', 'create_ticket')->sole()->inputs, 'param'));

        $this->import->refresh();
        $this->assertSame(['Our helpdesk', 'https://us.helpdesk.example.com/api'], [$this->import->name, $this->import->base_url], 'the name and address stay as the admin set them');
    }

    public function test_a_newer_file_keeps_the_triggers_offered_and_their_settings(): void
    {
        app(ImportedApis::class)->offerTriggers($this->import, ['list_tickets' => ['list_path' => '', 'id_path' => 'subject']]);

        app(ImportedApis::class)->reimport($this->import, $this->fixture('helpdesk-v2.yaml'));

        $action = $this->import->actions()->where('key', 'list_tickets')->sole();
        $this->assertTrue($action->trigger_enabled);
        $this->assertSame(['list_path' => '', 'id_path' => 'subject'], $action->trigger);
    }

    public function test_an_action_that_reappears_is_no_longer_marked_as_removed(): void
    {
        app(ImportedApis::class)->reimport($this->import, $this->fixture('helpdesk-v2.yaml'));
        app(ImportedApis::class)->reimport($this->import, $this->fixture('helpdesk.yaml'));

        $this->assertFalse($this->actions()['get_ticket']['removed_upstream']);
        $this->assertTrue($this->actions()['close_ticket']['removed_upstream']);
    }

    public function test_a_published_workflow_keeps_running_with_the_newer_definition(): void
    {
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return $host === 'eu.helpdesk.example.com' ? ['93.184.215.14'] : parent::resolve($host);
            }
        });
        Credential::factory()->for($this->workspace)->create(['id' => $this->settingId('helpdesk'), 'description' => 'helpdesk', 'type' => 'api_token', 'config' => ['header' => 'Authorization', 'prefix' => 'Bearer', 'token' => 't']]);
        $workflow = $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'list' => ["api.{$this->import->slug}.list_tickets", ['credential' => $this->settingId('helpdesk'), 'status' => 'open']]],
            ['start->list'],
        ), $this->workspace);

        app(ImportedApis::class)->reimport($this->import, $this->fixture('helpdesk-v2.yaml'));
        Http::fake(['eu.helpdesk.example.com/*' => Http::response([], 200, ['Content-Type' => 'application/json'])]);

        $this->assertSame(ExecutionStatus::Complete, $this->runWorkflow($workflow)->status);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://eu.helpdesk.example.com/api/v2/tickets?status=open');
    }

    public function test_an_org_admin_updates_an_api_from_a_newer_file_in_the_edit_dialog(): void
    {
        $admin = User::factory()->orgAdmin()->create();
        $read = fn (string $name, string $content, array $chosen) => $this->actingAs($admin)->postJson(route('admin.custom-nodes.read'), [
            'importFile' => UploadedFile::fake()->createWithContent($name, $content),
            'editingImport' => $this->import->id,
            'apiActions' => $chosen,
        ]);

        $this->actingAs($admin)->get(route('admin.custom-nodes'))->assertInertia(fn (Assert $page) => $page
            ->where('imports.0.id', $this->import->id)
            ->has('imports.0.edit.preview'));

        $read('old.json', $this->fixture('swagger-2.json'), [])->assertJsonValidationErrors(['importFile']);

        $chosen = ['list_tickets', 'create_ticket', 'get_ticket'];
        $newer = $read('helpdesk-v2.yaml', $this->fixture('helpdesk-v2.yaml'), $chosen)->assertOk();

        $this->assertEqualsCanonicalizing($chosen, $newer->json('apiActions'), 'what is checked in the dialog stays checked');
        $this->assertNotEmpty($newer->json('apiTriggers'));
        $preview = array_column($newer->json('preview.actions'), 'status', 'key');
        $this->assertSame(['list_tickets' => '', 'create_ticket' => '', 'close_ticket' => 'new', 'get_ticket' => 'removed'], $preview);
        $this->assertSame('Close a ticket', collect($newer->json('preview.actions'))->firstWhere('key', 'close_ticket')['label']);

        $this->assertSame('/tickets', $this->import->actions()->where('key', 'list_tickets')->value('path'), 'nothing changes until it is saved');

        $this->actingAs($admin)->put(route('admin.custom-nodes.update', $this->import->id), [
            'importKey' => $newer->json('importKey'),
            'apiName' => $this->import->name,
            'apiBaseUrl' => $this->import->base_url,
            'apiActions' => ['list_tickets', 'close_ticket'],
            'apiTriggers' => $newer->json('apiTriggers'),
        ])->assertSessionHasNoErrors();

        $actions = $this->actions();
        $this->assertSame('/v2/tickets', $actions['list_tickets']['path']);
        $this->assertSame([true, false, true], [$actions['close_ticket']['enabled'], $actions['get_ticket']['enabled'], $actions['get_ticket']['removed_upstream']]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'api_import.updated']);
    }
}
