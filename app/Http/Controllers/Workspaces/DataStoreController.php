<?php

namespace App\Http\Controllers\Workspaces;

use App\Enums\ValueType;
use App\Http\Controllers\Controller;
use App\Models\StoreEntry;
use App\Models\StoreValue;
use App\Models\Workspace;
use App\Services\DataStore;
use App\Support\Audit;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * A workspace's data store: named values and collections that workflows
 * read and write. The query string holds the search (q), and the
 * collection whose items are open (browse) with its own search (items_q)
 * and page (items).
 */
class DataStoreController extends Controller
{
    public function index(Request $request, Workspace $workspace, DataStore $store): Response
    {
        $search = (string) $request->query('q', '');
        $itemSearch = (string) $request->query('items_q', '');
        $browsing = $request->filled('browse')
            ? $workspace->storeEntries()->where('is_collection', true)->findOrFail($request->string('browse')->value())
            : null;

        $entries = $workspace->storeEntries()
            ->when(trim($search) !== '', fn (Builder $query) => $this->whereContains($query, 'key', $search))
            ->with(['values' => fn ($query) => $query->where('item_key', '')])
            ->withCount('values')
            ->orderBy('key')
            ->paginate(25)
            ->withQueryString();

        $items = $browsing?->values()
            ->when(trim($itemSearch) !== '', fn (Builder $query) => $this->whereContains($query, 'item_key', $itemSearch))
            ->orderBy('item_key')
            ->paginate(10, pageName: 'items');

        return Inertia::render('workspaces/data-store', [
            'title' => __('common.data_store').' · '.$workspace->name,
            'canManage' => $request->user()->can('manage-data-store', $workspace),
            'search' => $search,
            'valueCount' => __('workspaces.data_store.values_used', ['count' => number_format($store->count($workspace)), 'max' => number_format((int) config('workflows.store.max_values'))]),
            'types' => collect(ValueType::cases())->map(fn (ValueType $type): array => ['value' => $type->value, 'label' => $type->label()])->values(),
            'entries' => collect($entries->items())->map(fn (StoreEntry $entry): array => $this->entryProps($workspace, $entry))->values(),
            'paginator' => $this->paginatorProps($entries),
            'browsing' => $browsing ? [
                'id' => $browsing->id,
                'key' => $browsing->key,
                'type' => $browsing->type->value,
                'typeLabel' => $browsing->type->label(),
                'storeItemUrl' => route('workspaces.data-store.items.store', [$workspace, $browsing->id]),
            ] : null,
            'itemSearch' => $itemSearch,
            'items' => $items ? collect($items->items())->map(function (StoreValue $item) use ($workspace, $browsing): array {
                $shown = $this->toInput($browsing->type, $item->decoded());

                return [
                    'id' => $item->id,
                    'key' => $item->item_key,
                    'value' => Str::limit($shown, 80),
                    'title' => Str::limit($shown, 1000),
                    'updateUrl' => route('workspaces.data-store.items.update', [$workspace, $browsing->id, $item->id]),
                    'destroyUrl' => route('workspaces.data-store.items.destroy', [$workspace, $browsing->id, $item->id]),
                ];
            })->values() : [],
            'itemsPaginator' => $items ? $this->paginatorProps($items) : null,
            'storeUrl' => route('workspaces.data-store.store', $workspace),
            'url' => route('workspaces.data-store', $workspace),
            // The whole current value of the entry or item being edited, loaded when its form opens.
            'editing' => Inertia::optional(function () use ($request, $workspace, $store): ?array {
                $entry = $workspace->storeEntries()->find($request->string('edit')->value());

                return $entry ? ['id' => $entry->id, 'value' => $entry->is_collection ? '' : $this->toInput($entry->type, $store->read($entry))] : null;
            }),
            'editingItem' => Inertia::optional(function () use ($request, $browsing): ?array {
                $item = $browsing?->values()->find($request->string('edit_item')->value());

                return $item ? ['id' => $item->id, 'value' => $this->toInput($browsing->type, $item->decoded())] : null;
            }),
        ]);
    }

    public function store(Request $request, Workspace $workspace, DataStore $store): RedirectResponse
    {
        Gate::authorize('manage-data-store', $workspace);

        $validated = $request->validate([
            'key' => ['required', 'string', 'max:'.DataStore::KEY_MAX_LENGTH, 'regex:'.DataStore::KEY_PATTERN,
                Rule::unique('store_entries', 'key')->where('workspace_id', $workspace->id)],
            'type' => ['required', Rule::enum(ValueType::class)],
            'description' => ['nullable', 'string', 'max:255'],
        ], ['key.regex' => __('common.use_letters_numbers_and_underscores')]);

        $type = ValueType::from($validated['type']);
        $isCollection = $request->input('holds') === 'collection';
        $description = trim((string) $request->input('description')) ?: null;

        $entry = $this->attempt('value', fn () => $store->create($workspace, $validated['key'], $type, $isCollection, $isCollection ? null : $this->fromInput($type, (string) $request->input('value')), $request->boolean('readOnly'), $description));

        Audit::record('data_store.entry_created', $entry, $workspace, ['type' => $type->value, 'collection' => $entry->is_collection]);
        Inertia::flash('toast', ['text' => __('workspaces.data_store.entry_saved'), 'variant' => 'success']);

        return back();
    }

    /**
     * Change an entry's value, description and read-only flag. Its name,
     * type and kind are fixed once created.
     */
    public function update(Request $request, Workspace $workspace, string $entry, DataStore $store): RedirectResponse
    {
        Gate::authorize('manage-data-store', $workspace);

        $entry = $workspace->storeEntries()->findOrFail($entry);

        $request->validate(['description' => ['nullable', 'string', 'max:255']]);

        $value = (string) $request->input('value');
        $readOnly = $request->boolean('readOnly');
        $description = trim((string) $request->input('description'));

        $changed = array_keys(array_filter([
            'value' => ! $entry->is_collection && $value !== $this->toInput($entry->type, $store->read($entry)),
            'read_only' => $entry->read_only !== $readOnly,
            'description' => (string) $entry->description !== $description,
        ]));

        if (in_array('value', $changed, true)) {
            $this->attempt('value', fn () => $store->put($entry, $this->fromInput($entry->type, $value)));
        }

        $entry->update(['read_only' => $readOnly, 'description' => $description ?: null]);

        if ($changed !== []) {
            Audit::record('data_store.entry_updated', $entry, $workspace, ['changed' => $changed]);
        }

        Inertia::flash('toast', ['text' => __('workspaces.data_store.entry_saved'), 'variant' => 'success']);

        return back();
    }

    public function toggleReadOnly(Workspace $workspace, string $entry): RedirectResponse
    {
        Gate::authorize('manage-data-store', $workspace);

        $entry = $workspace->storeEntries()->findOrFail($entry);
        $entry->update(['read_only' => ! $entry->read_only]);

        Audit::record('data_store.entry_updated', $entry, $workspace, ['changed' => ['read_only'], 'read_only' => $entry->read_only]);

        return back();
    }

    public function destroy(Workspace $workspace, string $entry): RedirectResponse
    {
        Gate::authorize('manage-data-store', $workspace);

        $entry = $workspace->storeEntries()->findOrFail($entry);
        $entry->delete();

        Audit::record('data_store.entry_deleted', $entry, $workspace);
        Inertia::flash('toast', ['text' => __('workspaces.data_store.entry_deleted')]);

        return back();
    }

    public function storeItem(Request $request, Workspace $workspace, string $entry, DataStore $store): RedirectResponse
    {
        Gate::authorize('manage-data-store', $workspace);

        return $this->saveItem($request, $workspace, $this->collection($workspace, $entry), (string) $request->input('itemKey'), $store);
    }

    public function updateItem(Request $request, Workspace $workspace, string $entry, string $item, DataStore $store): RedirectResponse
    {
        Gate::authorize('manage-data-store', $workspace);

        $collection = $this->collection($workspace, $entry);

        return $this->saveItem($request, $workspace, $collection, $collection->values()->findOrFail($item)->item_key, $store);
    }

    public function destroyItem(Workspace $workspace, string $entry, string $item): RedirectResponse
    {
        Gate::authorize('manage-data-store', $workspace);

        $collection = $this->collection($workspace, $entry);
        $value = $collection->values()->findOrFail($item);
        $value->delete();

        Audit::record('data_store.item_deleted', $collection, $workspace, ['item' => $value->item_key]);
        Inertia::flash('toast', ['text' => __('workspaces.data_store.item_deleted')]);

        return back();
    }

    private function saveItem(Request $request, Workspace $workspace, StoreEntry $entry, string $itemKey, DataStore $store): RedirectResponse
    {
        $this->attempt(trim($itemKey) === '' ? 'itemKey' : 'itemValue', fn () => $store->put($entry, $this->fromInput($entry->type, (string) $request->input('itemValue')), $itemKey));

        Audit::record('data_store.item_saved', $entry, $workspace, ['item' => DataStore::cleanItemKey($itemKey)]);
        Inertia::flash('toast', ['text' => __('workspaces.data_store.item_saved'), 'variant' => 'success']);

        return back();
    }

    private function collection(Workspace $workspace, string $entry): StoreEntry
    {
        return $workspace->storeEntries()->where('is_collection', true)->findOrFail($entry);
    }

    /**
     * Run a store write, turning what the store refuses into a validation
     * error on the given field.
     *
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private function attempt(string $field, callable $write): mixed
    {
        try {
            return $write();
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages([$field => $e->getMessage()]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function entryProps(Workspace $workspace, StoreEntry $entry): array
    {
        $current = $entry->is_collection ? null : $this->toInput($entry->type, $entry->values->first()?->decoded());

        return [
            'id' => $entry->id,
            'key' => $entry->key,
            'description' => $entry->description,
            'type' => $entry->type->value,
            'typeLabel' => $entry->type->label(),
            'isCollection' => $entry->is_collection,
            'itemCount' => $entry->is_collection ? trans_choice('workspaces.data_store.item_count', $entry->values_count, ['count' => number_format($entry->values_count)]) : null,
            'value' => $current === null ? null : Str::limit($current, 120),
            'title' => $current === null ? null : Str::limit($current, 1000),
            'readOnly' => $entry->read_only,
            'updateUrl' => route('workspaces.data-store.update', [$workspace, $entry->id]),
            'readOnlyUrl' => route('workspaces.data-store.read-only', [$workspace, $entry->id]),
            'destroyUrl' => route('workspaces.data-store.destroy', [$workspace, $entry->id]),
        ];
    }

    /**
     * @param  LengthAwarePaginator<array-key, mixed>  $paginator
     * @return array{current_page: int, last_page: int, from: int|null, to: int|null, total: int}
     */
    private function paginatorProps(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
            'total' => $paginator->total(),
        ];
    }

    /**
     * A value as the form edits it: text as it is, anything else as JSON.
     */
    private function toInput(ValueType $type, mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_string($value) => $value,
            $type === ValueType::Object && $value === [] => '{}',
            default => (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
        };
    }

    /**
     * What the form's text stands for. Empty means the type's empty value,
     * except for a String, where it is the value.
     */
    private function fromInput(ValueType $type, string $input): ?string
    {
        return $type === ValueType::String || trim($input) !== '' ? $input : null;
    }

    /**
     * Keep the rows whose column contains $search, with %, _ and ! in the
     * search matched as themselves. The column is qualified with its table,
     * so "key", reserved in MySQL, needs no quoting.
     *
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     * @param  'key'|'item_key'  $column
     */
    private function whereContains(Builder $query, string $column, string $search): void
    {
        $query->whereRaw(
            match ($column) {
                'key' => "store_entries.key like ? escape '!'",
                'item_key' => "store_values.item_key like ? escape '!'",
            },
            ['%'.preg_replace('/[!%_]/', '!$0', trim($search)).'%'],
        );
    }
}
