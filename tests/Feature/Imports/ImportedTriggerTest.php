<?php

namespace Tests\Feature\Imports;

use App\Engine\ImportedApis;
use App\Engine\NodeRegistry;
use App\Enums\ExecutionStatus;
use App\Enums\ValueType;
use App\Enums\WorkspaceRole;
use App\Jobs\PollTrigger;
use App\Models\ApiImport;
use App\Models\Credential;
use App\Models\Execution;
use App\Models\StoreEntry;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTrigger;
use App\Models\Workspace;
use App\Services\DataStore;
use App\Services\Workflows;
use App\Support\HostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class ImportedTriggerTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    private Workspace $workspace;

    private ApiImport $helpdesk;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->workspace = Workspace::factory()->create();
        $this->helpdesk = $this->import('helpdesk.yaml');

        Credential::factory()->for($this->workspace)->create([
            'id' => $this->settingId('helpdesk'), 'description' => 'helpdesk', 'type' => 'api_token',
            'config' => ['header' => 'Authorization', 'prefix' => 'Bearer', 'token' => 'secret-token'],
        ]);

        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return in_array($host, ['eu.helpdesk.example.com', 'shop.example.com'], true) ? ['93.184.215.14'] : parent::resolve($host);
            }
        });
    }

    private function import(string $fixture): ApiImport
    {
        return app(ImportedApis::class)->import($this->workspace->organization, (string) file_get_contents(base_path("tests/Fixtures/OpenApi/{$fixture}")))['import'];
    }

    private function triggerType(ApiImport $import, string $key): string
    {
        return "api.{$import->slug}.{$key}.new_item";
    }

    /**
     * A workflow started by the trigger, published so it is polled.
     *
     * @param  array<string, mixed>  $config
     */
    private function publishWith(string $type, array $config): Workflow
    {
        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(['new' => [$type, $config]])]);
        app(Workflows::class)->publish($workflow);

        return $workflow;
    }

    private function poll(Workflow $workflow): void
    {
        PollTrigger::dispatchSync(WorkflowTrigger::query()->where('workflow_id', $workflow->id)->sole()->id);
    }

    /**
     * @return list<string> the IDs the runs received, in the order they started
     */
    private function idsStarted(Workflow $workflow): array
    {
        return Execution::query()->where('workflow_id', $workflow->id)->orderBy('id')->get()->map(fn (Execution $execution) => $execution->input['id'])->all();
    }

    public function test_a_list_action_is_a_trigger_whose_item_has_the_fields_the_file_describes(): void
    {
        $node = app(NodeRegistry::class)->make($this->triggerType($this->helpdesk, 'list_tickets'));

        $this->assertSame('New item in List tickets', $node->label());
        $this->assertSame(['Triggers', 'Acme Helpdesk'], $node->paletteGroup());
        $this->assertSame(['credential', 'status', 'x_request_id', 'newest_first', 'poll_minutes'], array_map(fn ($field) => $field->name, $node->inputs()));
        $this->assertSame(['id', 'subject', 'requester'], array_map(fn ($output) => $output->name, $node->outputs()[1]->children));
        $this->assertSame($this->triggerType($this->helpdesk, 'list_tickets'), $node->describe()['type']);
        $this->assertFalse(app(NodeRegistry::class)->has($this->triggerType($this->helpdesk, 'get_ticket')), 'a single ticket is not a list');
        $this->assertFalse(app(NodeRegistry::class)->has($this->triggerType($this->helpdesk, 'create_ticket')), 'not a GET');
    }

    public function test_a_trigger_saved_without_an_interval_checks_as_often_as_the_editor_shows(): void
    {
        $node = app(NodeRegistry::class)->make($this->triggerType($this->helpdesk, 'list_tickets'));
        $field = collect($node->inputs())->firstWhere('name', 'poll_minutes');

        $this->assertSame(15, $field->default);
        $this->assertSame(15, $node->pollEvery([]));
    }

    public function test_each_new_item_starts_a_run_oldest_first_after_a_first_check_that_only_notes_what_is_there(): void
    {
        Http::fake(['eu.helpdesk.example.com/*' => Http::sequence()
            ->push([['id' => 2, 'subject' => 'B'], ['id' => 1, 'subject' => 'A']])
            ->push([['id' => 4, 'subject' => 'D'], ['id' => 3, 'subject' => 'C'], ['id' => 2, 'subject' => 'B'], ['id' => 1, 'subject' => 'A']])
            ->push([['id' => 4, 'subject' => 'D'], ['id' => 3, 'subject' => 'C']])]);

        $workflow = $this->publishWith($this->triggerType($this->helpdesk, 'list_tickets'), [
            'credential' => $this->settingId('helpdesk'), 'status' => 'open', 'x_request_id' => 'abc',
        ]);

        $this->poll($workflow);
        $this->assertSame([], $this->idsStarted($workflow));

        $this->poll($workflow);
        $this->assertSame(['3', '4'], $this->idsStarted($workflow));
        $this->assertSame(['id' => '3', 'item' => ['id' => 3, 'subject' => 'C']], Execution::query()->where('workflow_id', $workflow->id)->orderBy('id')->first()->input);

        $this->poll($workflow);
        $this->assertSame(['3', '4'], $this->idsStarted($workflow), 'items seen before start nothing again');

        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === 'https://eu.helpdesk.example.com/api/tickets?status=open'
            && $request->header('Authorization') === ['Bearer secret-token']
            && $request->header('X-Request-Id') === ['abc']);
    }

    public function test_items_past_the_workflows_runs_per_minute_are_queued_and_all_run_in_order(): void
    {
        Http::fake(['eu.helpdesk.example.com/*' => Http::sequence()
            ->push([])
            ->push([['id' => 3, 'subject' => 'C'], ['id' => 2, 'subject' => 'B'], ['id' => 1, 'subject' => 'A']])]);
        $workflow = $this->publishWith($this->triggerType($this->helpdesk, 'list_tickets'), ['credential' => $this->settingId('helpdesk'), 'status' => 'open']);
        $workflow->update(['max_runs_per_minute' => 1]);
        $this->poll($workflow);

        $this->poll($workflow);

        $this->assertSame([ExecutionStatus::Complete, ExecutionStatus::Queued, ExecutionStatus::Queued], $workflow->executions()->orderBy('id')->pluck('status')->all());

        foreach ([1, 2] as $minute) {
            $this->travel(61)->seconds();
            $this->artisan('workflows:start-queued-runs')->assertSuccessful();
        }

        $this->assertSame(['1', '2', '3'], $workflow->executions()->where('status', ExecutionStatus::Complete)->orderBy('started_at')->get()->map(fn (Execution $execution) => $execution->input['id'])->all());
    }

    public function test_a_store_value_that_points_the_trigger_at_another_list_starts_no_runs_for_what_is_in_it(): void
    {
        $shop = $this->import('shop.yaml');
        $entry = StoreEntry::factory()->for($this->workspace)->type(ValueType::String)->holding('north')->create(['key' => 'shop']);

        Http::fake([
            'shop.example.com/v1/orders?shop=north' => Http::response(['data' => [['id' => 'n1']]]),
            'shop.example.com/v1/orders?shop=south' => Http::sequence()
                ->push(['data' => [['id' => 's2'], ['id' => 's1']]])
                ->push(['data' => [['id' => 's3'], ['id' => 's2'], ['id' => 's1']]]),
        ]);

        $workflow = $this->publishWith($this->triggerType($shop, 'list_orders'), ['shop' => '{{ store.shop }}']);
        $this->poll($workflow);

        app(DataStore::class)->put($entry, 'south');
        $this->poll($workflow);
        $this->assertSame([], $this->idsStarted($workflow), 'the other list\'s items were already there');

        $this->poll($workflow);
        $this->assertSame(['s3'], $this->idsStarted($workflow));
    }

    public function test_a_trigger_that_is_turned_off_or_deleted_is_not_checked_and_cannot_be_published(): void
    {
        Http::fake(['eu.helpdesk.example.com/*' => Http::response([])]);
        $type = $this->triggerType($this->helpdesk, 'list_tickets');
        $workflow = $this->publishWith($type, ['credential' => $this->settingId('helpdesk')]);

        app(ImportedApis::class)->offerTriggers($this->helpdesk, []);
        $this->poll($workflow);
        Http::assertNothingSent();

        try {
            app(Workflows::class)->publish($workflow);
            $this->fail('Publishing should have been refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('turned off', implode(' ', $e->errors()['graph']));
        }

        $this->helpdesk->delete();
        $this->poll($workflow);
        Http::assertNothingSent();
    }

    public function test_its_settings_can_read_the_data_store_and_secrets_but_not_run_data(): void
    {
        $shop = $this->import('shop.yaml');
        $type = $this->triggerType($shop, 'list_orders');
        StoreEntry::factory()->for($this->workspace)->type(ValueType::String)->holding('north')->create(['key' => 'shop']);

        $this->publishWith($type, ['shop' => '{{ store.shop ~ secrets.suffix }}']);

        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(['new' => [$type, ['shop' => '{{ trigger.id }}']]])]);

        try {
            app(Workflows::class)->publish($workflow);
            $this->fail('Publishing should have been refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString(__('imports.trigger.only_store_and_secrets'), implode(' ', $e->errors()['graph']));
        }
    }

    public function test_a_choice_setting_is_sent_as_chosen_and_never_read_as_a_placeholder(): void
    {
        Http::fake(['eu.helpdesk.example.com/*' => Http::response([])]);

        $workflow = $this->publishWith($this->triggerType($this->helpdesk, 'list_tickets'), [
            'credential' => $this->settingId('helpdesk'),
            'status' => '{{ trigger.id }}',
        ]);
        $this->poll($workflow);

        Http::assertSent(fn (Request $request) => str_contains(urldecode($request->url()), 'status={{ trigger.id }}'));
    }

    public function test_check_now_shows_the_newest_items_with_the_panels_settings_and_starts_nothing(): void
    {
        $user = User::factory()->memberOf($this->workspace, WorkspaceRole::Editor)->create();
        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(['new' => [$this->triggerType($this->helpdesk, 'list_tickets'), []]])]);

        Http::fake([
            'eu.helpdesk.example.com/api/tickets?status=open' => Http::response([['id' => 5, 'subject' => 'E'], ['subject' => 'No ID'], ['id' => 4], ['id' => 3], ['id' => 2]]),
            'eu.helpdesk.example.com/api/tickets?status=closed' => Http::response(['tickets' => []]),
        ]);

        $editor = Livewire::actingAs($user)->test('pages::workflows.edit', ['workspace' => $this->workspace, 'workflow' => $workflow])
            ->call('selectNode', 'new')
            ->set('form.credential', $this->settingId('helpdesk'))
            ->set('form.status', 'open')
            ->call('checkTrigger');

        $check = $editor->get('triggerCheck');
        $this->assertSame(5, $check['total']);
        $this->assertSame(['5', '4', '3'], array_column($check['events'], 'id'), 'the newest three, as runs would receive them');
        $this->assertSame('1 of 5 items has no value at id and would be skipped.', $check['warning']);

        $editor->set('form.status', 'closed')->call('checkTrigger')->assertSet('triggerCheck', ['error' => 'The API\'s answer isn\'t a list.']);

        $this->assertSame(0, Execution::query()->count());

        $viewer = User::factory()->memberOf($this->workspace, WorkspaceRole::Viewer)->create();
        Livewire::actingAs($viewer)->test('pages::workflows.edit', ['workspace' => $this->workspace, 'workflow' => $workflow])
            ->call('selectNode', 'new')
            ->call('checkTrigger')
            ->assertForbidden();
    }
}
