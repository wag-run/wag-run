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
use Livewire\Livewire;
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
    private function operations(): array
    {
        return $this->import->operations()->orderBy('id')->get()
            ->mapWithKeys(fn ($operation) => [$operation->key => ['enabled' => $operation->enabled, 'removed_upstream' => $operation->removed_upstream, 'path' => $operation->path]])
            ->all();
    }

    public function test_a_newer_file_updates_operations_by_key_adds_new_ones_unoffered_and_keeps_removed_ones(): void
    {
        $this->import->update(['name' => 'Our helpdesk', 'base_url' => 'https://us.helpdesk.example.com/api']);

        $changes = app(ImportedApis::class)->reimport($this->import, $this->fixture('helpdesk-v2.yaml'));

        $this->assertSame(['added' => ['close_ticket'], 'updated' => ['list_tickets', 'create_ticket'], 'removed' => ['get_ticket']], array_intersect_key($changes, array_flip(['added', 'updated', 'removed'])));
        $this->assertSame([
            'list_tickets' => ['enabled' => true, 'removed_upstream' => false, 'path' => '/v2/tickets'],
            'create_ticket' => ['enabled' => false, 'removed_upstream' => false, 'path' => '/v2/tickets'],
            'get_ticket' => ['enabled' => true, 'removed_upstream' => true, 'path' => '/tickets/{id}'],
            'close_ticket' => ['enabled' => false, 'removed_upstream' => false, 'path' => '/tickets/{id}/close'],
        ], $this->operations());
        $this->assertContains('category', array_column($this->import->operations()->where('key', 'create_ticket')->sole()->inputs, 'param'));

        $this->import->refresh();
        $this->assertSame(['Our helpdesk', 'https://us.helpdesk.example.com/api'], [$this->import->name, $this->import->base_url], 'the name and address stay as the admin set them');
    }

    public function test_a_newer_file_keeps_the_triggers_offered_and_their_settings(): void
    {
        app(ImportedApis::class)->offerTriggers($this->import, ['list_tickets' => ['list_path' => '', 'id_path' => 'subject']]);

        app(ImportedApis::class)->reimport($this->import, $this->fixture('helpdesk-v2.yaml'));

        $operation = $this->import->operations()->where('key', 'list_tickets')->sole();
        $this->assertTrue($operation->trigger_enabled);
        $this->assertSame(['list_path' => '', 'id_path' => 'subject'], $operation->trigger);
    }

    public function test_an_operation_that_reappears_is_no_longer_marked_as_removed(): void
    {
        app(ImportedApis::class)->reimport($this->import, $this->fixture('helpdesk-v2.yaml'));
        app(ImportedApis::class)->reimport($this->import, $this->fixture('helpdesk.yaml'));

        $this->assertFalse($this->operations()['get_ticket']['removed_upstream']);
        $this->assertTrue($this->operations()['close_ticket']['removed_upstream']);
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
        $page = Livewire::actingAs(User::factory()->orgAdmin()->create())
            ->test('pages::admin.third-party-nodes')
            ->call('editImport', $this->import->id)
            ->assertSeeHtml('data-test="import-tab-file"')
            ->set('importFile', UploadedFile::fake()->createWithContent('old.json', $this->fixture('swagger-2.json')))
            ->assertHasErrors(['importFile'])
            ->assertSeeHtml('data-test="open-file-tab"')
            ->set('apiOperations', ['list_tickets', 'create_ticket', 'get_ticket'])
            ->set('importFile', UploadedFile::fake()->createWithContent('helpdesk-v2.yaml', $this->fixture('helpdesk-v2.yaml')))
            ->assertHasNoErrors()
            ->assertSet('apiOperations', ['list_tickets', 'create_ticket', 'get_ticket'], 'what is checked in the dialog stays checked')
            ->assertSeeHtml('data-test="newer-file-read"')
            ->assertSeeHtmlInOrder(['Close a ticket', 'data-test="operation-new"'])
            ->assertSeeHtml('data-test="operation-removed"');

        $preview = array_column($page->get('importPreview')['operations'], 'status', 'key');
        $this->assertSame(['list_tickets' => '', 'create_ticket' => '', 'close_ticket' => 'new', 'get_ticket' => 'removed'], $preview);

        $this->assertSame('/tickets', $this->import->operations()->where('key', 'list_tickets')->value('path'), 'nothing changes until it is saved');

        $page->set('apiOperations', ['list_tickets', 'close_ticket'])->call('saveEdit')->assertHasNoErrors();

        $operations = $this->operations();
        $this->assertSame('/v2/tickets', $operations['list_tickets']['path']);
        $this->assertSame([true, false, true], [$operations['close_ticket']['enabled'], $operations['get_ticket']['enabled'], $operations['get_ticket']['removed_upstream']]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'api_import.updated']);
    }
}
