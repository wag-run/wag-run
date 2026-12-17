<?php

namespace Tests\Feature\Workspaces;

use App\Enums\ValueType;
use App\Enums\WorkspaceRole;
use App\Models\AuditLog;
use App\Models\StoreEntry;
use App\Models\StoreValue;
use App\Models\User;
use App\Models\Workspace;
use App\Services\DataStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DataStoreTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = Workspace::factory()->create();
    }

    private function user(WorkspaceRole $role): User
    {
        return User::factory()->memberOf($this->workspace, $role)->create();
    }

    private function as(WorkspaceRole $role = WorkspaceRole::Editor): static
    {
        return $this->actingAs($this->user($role));
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed> the page's props
     */
    private function props(array $query = [], WorkspaceRole $role = WorkspaceRole::Editor, array $only = []): array
    {
        $props = [];
        $this->as($role)->get(route('workspaces.data-store', [$this->workspace, ...$query]))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$props, $only) {
                $page->component('workspaces/data-store');
                $props = $page->toArray()['props'];

                if ($only !== []) {
                    $page->reloadOnly($only, function (Assert $reloaded) use (&$props) {
                        $props = [...$props, ...$reloaded->toArray()['props']];
                    });
                }
            });

        return $props;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function store(array $data): TestResponse
    {
        return $this->post(route('workspaces.data-store.store', $this->workspace), ['type' => 'string', 'holds' => 'single', 'value' => '', 'readOnly' => false, 'description' => '', ...$data]);
    }

    private function read(string $key, ?string $itemKey = null): mixed
    {
        $store = app(DataStore::class);

        return $store->read($store->entry($this->workspace, $key), $itemKey);
    }

    /**
     * @return list<array{string, array<string, mixed>|null}> each audit entry's action and metadata, oldest first
     */
    private function audited(): array
    {
        return AuditLog::query()->oldest('created_at')->orderBy('id')->get()->map(fn (AuditLog $log) => [$log->action, $log->metadata])->all();
    }

    public function test_a_viewer_sees_names_types_and_values_but_cannot_change_anything(): void
    {
        StoreEntry::factory()->for($this->workspace)->type(ValueType::Number)->holding(42)->create(['key' => 'threshold', 'description' => 'Alert above this']);
        StoreEntry::factory()->for($this->workspace)->type(ValueType::Boolean)->collection()->readOnly()->holding(['T-1' => true])->create(['key' => 'seen_tickets']);
        $other = StoreEntry::factory()->collection()->holding(['T-9' => 'elsewhere'])->create(['key' => 'other_workspace']);

        $props = $this->props(role: WorkspaceRole::Viewer);
        $this->assertFalse($props['canManage']);
        $this->assertSame(
            [['seen_tickets', 'Boolean', true, '1 item', true, null, null], ['threshold', 'Number', false, null, false, 'Alert above this', '42']],
            array_map(fn (array $entry) => [$entry['key'], $entry['typeLabel'], $entry['isCollection'], $entry['itemCount'], $entry['readOnly'], $entry['description'], $entry['value']], $props['entries']),
        );

        $threshold = $this->workspace->storeEntries()->where('key', 'threshold')->sole();
        $seen = $this->workspace->storeEntries()->where('key', 'seen_tickets')->sole();

        $this->assertSame(['T-1'], array_column($this->props(['browse' => $seen->id], WorkspaceRole::Viewer)['items'], 'key'));
        $this->as(WorkspaceRole::Viewer)->get(route('workspaces.data-store', [$this->workspace, 'browse' => $other->id]))->assertNotFound();

        $this->as(WorkspaceRole::Viewer);
        $this->store(['key' => 'sneaky'])->assertForbidden();
        $this->put(route('workspaces.data-store.update', [$this->workspace, $threshold->id]), ['value' => '1'])->assertForbidden();
        $this->patch(route('workspaces.data-store.read-only', [$this->workspace, $threshold->id]))->assertForbidden();
        $this->delete(route('workspaces.data-store.destroy', [$this->workspace, $threshold->id]))->assertForbidden();
        $this->post(route('workspaces.data-store.items.store', [$this->workspace, $seen->id]), ['itemKey' => 'T-2', 'itemValue' => 'true'])->assertForbidden();
        $this->put(route('workspaces.data-store.items.update', [$this->workspace, $seen->id, $seen->values()->sole()->id]), ['itemValue' => 'false'])->assertForbidden();
        $this->delete(route('workspaces.data-store.items.destroy', [$this->workspace, $seen->id, $seen->values()->sole()->id]))->assertForbidden();

        $this->assertSame(2, $this->workspace->storeEntries()->count());
        $this->assertSame(1, $seen->values()->count());
        $this->assertSame(0, AuditLog::count());
    }

    public function test_an_editor_adds_a_typed_entry_with_its_current_value(): void
    {
        $this->as()->store(['key' => 'threshold', 'type' => 'number', 'value' => '42', 'description' => 'Alert above this'])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.variant', 'success');

        $entry = $this->workspace->storeEntries()->sole();
        $this->assertSame(['threshold', ValueType::Number, false, false, 'Alert above this'], [$entry->key, $entry->type, $entry->is_collection, $entry->read_only, $entry->description]);
        $this->assertSame(42, $this->read('threshold'));
        $this->assertSame([['data_store.entry_created', ['type' => 'number', 'collection' => false]]], $this->audited());
        $this->assertSame('threshold', AuditLog::sole()->subject_label);
    }

    public function test_an_entry_left_without_a_value_starts_as_its_types_empty_value(): void
    {
        $this->as();

        foreach (['string' => '', 'number' => 0, 'boolean' => false, 'object' => [], 'array' => [], 'datetime' => null] as $type => $empty) {
            $this->store(['key' => "empty_{$type}", 'type' => $type])->assertSessionHasNoErrors();

            $this->assertSame($empty, $this->read("empty_{$type}"));
        }

        $this->assertSame('{}', StoreValue::query()->whereRelation('entry', 'key', 'empty_object')->sole()->value);
    }

    public function test_a_collection_starts_with_no_items(): void
    {
        $this->as()->store(['key' => 'failures', 'type' => 'number', 'holds' => 'collection', 'value' => '5'])->assertSessionHasNoErrors();

        $this->assertTrue($this->workspace->storeEntries()->sole()->is_collection);
        $this->assertSame([], $this->read('failures'));
    }

    public function test_a_name_must_be_usable_in_a_placeholder_and_unique_in_the_workspace(): void
    {
        StoreEntry::factory()->for($this->workspace)->create(['key' => 'taken']);
        StoreEntry::factory()->create(['key' => 'used_elsewhere']);

        $this->as();
        $this->store(['key' => 'has-dash'])->assertSessionHasErrors(['key' => __('common.use_letters_numbers_and_underscores')]);
        $this->store(['key' => '9lives'])->assertSessionHasErrors(['key' => __('common.use_letters_numbers_and_underscores')]);
        $this->store(['key' => 'taken'])->assertSessionHasErrors(['key' => 'The key has already been taken.']);
        $this->store(['key' => 'used_elsewhere'])->assertSessionHasNoErrors();
    }

    public function test_a_value_that_does_not_fit_the_type_is_refused_and_nothing_is_saved(): void
    {
        $this->as()->store(['key' => 'threshold', 'type' => 'number', 'value' => 'lots'])
            ->assertSessionHasErrors(['value' => 'Expected Number, but got the text "lots".']);

        $this->assertSame(0, StoreEntry::count());
    }

    public function test_editing_changes_the_value_description_and_read_only_but_not_the_name_type_or_kind(): void
    {
        $entry = StoreEntry::factory()->for($this->workspace)->type(ValueType::Object)->holding(['a' => 1])->create(['key' => 'settings']);

        $props = $this->props(['edit' => $entry->id], only: ['editing']);
        $this->assertSame(['id' => $entry->id, 'value' => "{\n    \"a\": 1\n}"], $props['editing']);
        $this->assertSame(['settings', 'object', false], [$props['entries'][0]['key'], $props['entries'][0]['type'], $props['entries'][0]['isCollection']]);

        $this->put(route('workspaces.data-store.update', [$this->workspace, $entry->id]), ['key' => 'renamed', 'type' => 'string', 'holds' => 'collection', 'value' => '{"a": 2}', 'readOnly' => true, 'description' => ''])
            ->assertSessionHasNoErrors();

        $entry->refresh();
        $this->assertSame(['settings', ValueType::Object, false, true], [$entry->key, $entry->type, $entry->is_collection, $entry->read_only]);
        $this->assertSame(['a' => 2], $this->read('settings'));
        $this->assertSame([['data_store.entry_updated', ['changed' => ['value', 'read_only']]]], $this->audited());
    }

    public function test_the_whole_value_loads_only_when_the_form_asks_for_it(): void
    {
        StoreEntry::factory()->for($this->workspace)->holding(str_repeat('x', 500))->create(['key' => 'long']);

        $props = $this->props(['edit' => 1]);

        $this->assertArrayNotHasKey('editing', $props);
        $this->assertSame(120, mb_strlen($props['entries'][0]['value']) - 3);
    }

    public function test_people_can_still_edit_a_read_only_entry(): void
    {
        $entry = StoreEntry::factory()->for($this->workspace)->readOnly()->holding('https://old.example.com')->create(['key' => 'api_base_url']);

        $this->as()->put(route('workspaces.data-store.update', [$this->workspace, $entry->id]), ['value' => 'https://new.example.com', 'readOnly' => true, 'description' => ''])
            ->assertSessionHasNoErrors();

        $this->assertSame('https://new.example.com', $this->read('api_base_url'));
    }

    public function test_the_read_only_toggle_switches_an_entry_and_is_audited(): void
    {
        $entry = StoreEntry::factory()->for($this->workspace)->create(['key' => 'api_base_url']);

        $this->as()->patch(route('workspaces.data-store.read-only', [$this->workspace, $entry->id]));
        $this->assertTrue($entry->refresh()->read_only);

        $this->patch(route('workspaces.data-store.read-only', [$this->workspace, $entry->id]));
        $this->assertFalse($entry->refresh()->read_only);

        $this->assertSame([
            ['data_store.entry_updated', ['changed' => ['read_only'], 'read_only' => true]],
            ['data_store.entry_updated', ['changed' => ['read_only'], 'read_only' => false]],
        ], $this->audited());
    }

    public function test_deleting_an_entry_deletes_its_values(): void
    {
        $entry = StoreEntry::factory()->for($this->workspace)->type(ValueType::Number)->collection()->holding(['a' => 1, 'b' => 2])->create(['key' => 'counts']);

        $this->as()->delete(route('workspaces.data-store.destroy', [$this->workspace, $entry->id]));

        $this->assertSame(0, StoreEntry::count());
        $this->assertSame(0, StoreValue::count());
        $this->assertSame([['data_store.entry_deleted', null]], $this->audited());
        $this->assertSame('counts', AuditLog::sole()->subject_label);
    }

    public function test_an_editor_adds_edits_and_deletes_a_collections_items(): void
    {
        $entry = StoreEntry::factory()->for($this->workspace)->type(ValueType::Number)->collection()->holding(['acme' => 1])->create(['key' => 'failures']);
        $this->assertSame(['acme'], array_column($this->props(['browse' => $entry->id])['items'], 'key'));

        $this->post(route('workspaces.data-store.items.store', [$this->workspace, $entry->id]), ['itemKey' => 'globex', 'itemValue' => '3'])->assertSessionHasNoErrors();
        $this->assertSame(['acme' => 1, 'globex' => 3], $this->read('failures'));

        $acme = $entry->values()->where('item_key', 'acme')->sole();
        $this->assertSame(['id' => $acme->id, 'value' => '1'], $this->props(['browse' => $entry->id, 'edit_item' => $acme->id], only: ['editingItem'])['editingItem']);
        $this->put(route('workspaces.data-store.items.update', [$this->workspace, $entry->id, $acme->id]), ['itemKey' => 'changed', 'itemValue' => '10'])->assertSessionHasNoErrors();
        $this->assertSame(['acme' => 10, 'globex' => 3], $this->read('failures'));

        $this->post(route('workspaces.data-store.items.store', [$this->workspace, $entry->id]), ['itemKey' => 'bad', 'itemValue' => 'many'])->assertSessionHasErrors('itemValue');
        $this->post(route('workspaces.data-store.items.store', [$this->workspace, $entry->id]), ['itemKey' => ' ', 'itemValue' => '1'])->assertSessionHasErrors('itemKey');

        $this->delete(route('workspaces.data-store.items.destroy', [$this->workspace, $entry->id, $entry->values()->where('item_key', 'globex')->sole()->id]));
        $this->assertSame(['acme' => 10], $this->read('failures'));

        $this->assertSame([
            ['data_store.item_saved', ['item' => 'globex']],
            ['data_store.item_saved', ['item' => 'acme']],
            ['data_store.item_deleted', ['item' => 'globex']],
        ], $this->audited());
    }

    public function test_items_belong_to_a_collection_in_this_workspace(): void
    {
        $single = StoreEntry::factory()->for($this->workspace)->create(['key' => 'single']);
        $other = StoreEntry::factory()->collection()->holding(['T-9' => 'elsewhere'])->create(['key' => 'other_workspace']);

        $this->as();
        $this->post(route('workspaces.data-store.items.store', [$this->workspace, $single->id]), ['itemKey' => 'a', 'itemValue' => 'x'])->assertNotFound();
        $this->post(route('workspaces.data-store.items.store', [$this->workspace, $other->id]), ['itemKey' => 'a', 'itemValue' => 'x'])->assertNotFound();
        $this->delete(route('workspaces.data-store.items.destroy', [$this->workspace, $other->id, $other->values()->sole()->id]))->assertNotFound();

        $this->assertSame(1, $other->values()->count());
    }

    public function test_searching_narrows_entries_and_items_by_key_and_treats_wildcards_as_text(): void
    {
        StoreEntry::factory()->for($this->workspace)->create(['key' => 'order_total']);
        StoreEntry::factory()->for($this->workspace)->create(['key' => 'orderXcount']);
        $items = StoreEntry::factory()->for($this->workspace)->collection()->holding(['a_1' => 'x', 'ab1' => 'y'])->create(['key' => 'invoices']);

        $this->assertSame(['order_total'], array_column($this->props(['q' => 'order_'])['entries'], 'key'));
        $this->assertSame(['a_1'], array_column($this->props(['browse' => $items->id, 'items_q' => 'a_'])['items'], 'key'));
    }

    public function test_a_value_added_here_counts_toward_the_workspaces_limit(): void
    {
        config(['workflows.store.max_values' => 1]);
        StoreEntry::factory()->for($this->workspace)->create(['key' => 'first']);

        $this->as()->store(['key' => 'second'])->assertSessionHasErrors('value');

        $this->assertSame(['first'], $this->workspace->storeEntries()->pluck('key')->all());
    }

    public function test_the_sidebar_and_overview_link_to_the_data_store(): void
    {
        StoreEntry::factory()->for($this->workspace)->count(2)->create();

        $this->actingAs($this->user(WorkspaceRole::Viewer))->get(route('workspaces.show', $this->workspace))
            ->assertInertia(fn (Assert $page) => $page->where('cards.0', ['key' => 'data_store', 'label' => 'Data store', 'count' => 2, 'url' => route('workspaces.data-store', $this->workspace), 'icon' => 'circle-stack']));
        $this->actingAs($this->user(WorkspaceRole::Guest))->get(route('workspaces.show', $this->workspace))
            ->assertDontSee(route('workspaces.data-store', $this->workspace), false);
    }
}
