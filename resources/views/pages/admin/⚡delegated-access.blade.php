<?php

use App\Enums\DelegatedAccessMethod;
use App\Models\DelegatedAccess;
use App\Models\OidcProvider;
use App\Models\Organization;
use App\Models\Workflow;
use App\Services\DelegatedTokens;
use App\Support\Audit;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The services runs may call as the members who sign in with one sign-in
 * provider: the allowlist workflow editors choose from ({@see DelegatedAccess}).
 */
new class extends Component {
    #[Locked]
    public string $providerId = '';

    #[Locked]
    public ?string $editingId = null;

    public string $name = '';

    public string $description = '';

    public string $method = 'refresh_token';

    public string $scopes = '';

    public string $audience = '';

    public string $resource = '';

    public string $addresses = '';

    public bool $allWorkspaces = true;

    /**
     * @var list<string>
     */
    public array $workspaceIds = [];

    /**
     * What "Try it as me" got, for the form as it was when tried.
     *
     * @var array{ok: bool, message: string}|null
     */
    public ?array $tried = null;

    public function mount(OidcProvider $provider): void
    {
        abort_unless($provider->organization_id === Organization::current()?->id, 404);

        $this->providerId = $provider->id;
    }

    #[Computed]
    public function provider(): OidcProvider
    {
        return Organization::current()->oidcProviders()->findOrFail($this->providerId);
    }

    /**
     * @return Collection<int, DelegatedAccess>
     */
    #[Computed]
    public function entries(): Collection
    {
        return $this->provider->delegatedAccesses()->orderBy('name')->get();
    }

    /**
     * How many members who sign in with the provider have a kept sign-in, so
     * runs can act as them, out of all of them.
     *
     * @return array{ready: int, total: int}
     */
    #[Computed]
    public function readiness(): array
    {
        $identities = $this->provider->identities();

        return [
            'ready' => (clone $identities)->whereNotNull('refresh_token')->count(),
            'total' => $identities->count(),
        ];
    }

    /**
     * How many of the organization's workflows use each entry, by id.
     *
     * @return array<string, int>
     */
    #[Computed]
    public function usage(): array
    {
        $counts = [];
        $workflows = Workflow::query()->whereIn('workspace_id', Organization::current()->workspaces()->select('id'))->with('publishedVersion')->get();

        foreach ($workflows as $workflow) {
            foreach (array_unique(array_filter(array_map(fn (string $id) => DelegatedAccess::idFromReference($id), $workflow->credentialIds()))) as $entryId) {
                $counts[$entryId] = ($counts[$entryId] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function workspaces(): array
    {
        return Organization::current()->workspaces()->orderBy('name')->pluck('name', 'id')->all();
    }

    public function create(): void
    {
        $this->authorize('org-admin');
        $this->resetForm();
        Flux::modal('delegated-access-form')->show();
    }

    public function edit(string $id): void
    {
        $this->authorize('org-admin');

        $entry = $this->findEntry($id);
        $this->resetForm();
        $this->editingId = $entry->id;
        $this->name = $entry->name;
        $this->description = (string) $entry->description;
        $this->method = $entry->method->value;
        $this->scopes = (string) $entry->scopes;
        $this->audience = (string) $entry->audience;
        $this->resource = (string) $entry->resource;
        $this->addresses = implode("\n", $entry->addressList());
        $this->allWorkspaces = $entry->workspace_ids === null;
        $this->workspaceIds = array_map('strval', $entry->workspace_ids ?? []);

        Flux::modal('delegated-access-form')->show();
    }

    public function updated(string $property): void
    {
        if ($property !== 'tried') {
            $this->tried = null;
        }
    }

    public function save(): void
    {
        $this->authorize('org-admin');

        $this->validate($this->rules());

        $entry = $this->editingId ? $this->findEntry($this->editingId) : $this->provider->delegatedAccesses()->make();
        $creating = ! $entry->exists;
        $firstForProvider = $creating && ! $this->provider->delegatesAccess();

        $entry->fill($this->attributes())->save();

        Audit::record($creating ? 'delegated_access.created' : 'delegated_access.updated', $entry, metadata: array_filter([
            'provider' => $this->provider->name,
            'method' => $entry->method->value,
            'scopes' => $entry->scopes,
            'audience' => $entry->audience,
        ]), label: $entry->name);

        Flux::modal('delegated-access-form')->close();
        Flux::toast(variant: 'success', text: $firstForProvider
            ? __('delegated_access.admin.saved_first', ['provider' => $this->provider->name])
            : __('delegated_access.admin.saved'));
        $this->resetForm();
    }

    public function delete(string $id, DelegatedTokens $tokens): void
    {
        $this->authorize('org-admin');

        $entry = $this->findEntry($id);
        $entry->delete();
        Audit::record('delegated_access.deleted', $entry, metadata: ['provider' => $this->provider->name], label: $entry->name);

        if (! $this->provider->delegatesAccess()) {
            $tokens->forget($this->provider);
        }

        Flux::toast(text: __('delegated_access.admin.deleted'));
    }

    /**
     * Get a token for the form's settings as the admin, so they can check
     * them before editors rely on them. Nothing is saved or kept.
     */
    public function tryAsMe(DelegatedTokens $tokens): void
    {
        $this->authorize('org-admin');

        $this->validate($this->rules());

        $entry = $this->provider->delegatedAccesses()->make($this->attributes());
        $entry->setRelation('provider', $this->provider);

        try {
            $result = $tokens->tryAs($entry, Auth::user());
            $this->tried = ['ok' => true, 'message' => __('delegated_access.admin.try_worked', [
                'minutes' => max(1, intdiv($result['expires_in'], 60)),
                'scopes' => $result['scope'] ?? $entry->scopes ?? '',
            ])];
        } catch (RuntimeException $exception) {
            $this->tried = ['ok' => false, 'message' => $exception->getMessage()];
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $method = DelegatedAccessMethod::tryFrom($this->method);

        return [
            'name' => ['required', 'string', 'max:100', Rule::unique('delegated_accesses', 'name')->where('oidc_provider_id', $this->providerId)->ignore($this->editingId)],
            'description' => ['nullable', 'string', 'max:255'],
            'method' => ['required', Rule::enum(DelegatedAccessMethod::class)],
            'scopes' => [$method?->usesAudience() ? 'nullable' : 'required', 'string', 'max:2000'],
            'audience' => [$method?->usesAudience() ? 'required' : 'nullable', 'string', 'max:255'],
            'resource' => ['nullable', 'url', 'max:255'],
            'addresses' => ['required', 'string', 'max:2000', function (string $attribute, mixed $value, Closure $fail) {
                foreach (preg_split('/\s+/', trim((string) $value), flags: PREG_SPLIT_NO_EMPTY) ?: [] as $address) {
                    if (! in_array(strtolower((string) parse_url($address, PHP_URL_SCHEME)), ['http', 'https'], true) || blank(parse_url($address, PHP_URL_HOST))) {
                        $fail(__('delegated_access.admin.address_not_a_url', ['address' => $address]));
                    }
                }
            }],
            'workspaceIds' => [$this->allWorkspaces ? 'nullable' : 'required', 'array'],
            'workspaceIds.*' => [Rule::in(array_map('strval', array_keys($this->workspaces)))],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function attributes(): array
    {
        $method = DelegatedAccessMethod::from($this->method);

        return [
            'name' => trim($this->name),
            'description' => trim($this->description) ?: null,
            'method' => $method,
            'scopes' => trim((string) preg_replace('/\s+/', ' ', $this->scopes)) ?: null,
            'audience' => $method->usesAudience() ? (trim($this->audience) ?: null) : null,
            'resource' => $method->usesAudience() ? (trim($this->resource) ?: null) : null,
            'addresses' => implode("\n", preg_split('/\s+/', trim($this->addresses), flags: PREG_SPLIT_NO_EMPTY) ?: []),
            'workspace_ids' => $this->allWorkspaces ? null : array_values(array_map('intval', $this->workspaceIds)),
        ];
    }

    protected function resetForm(): void
    {
        $this->reset('editingId', 'name', 'description', 'method', 'scopes', 'audience', 'resource', 'addresses', 'allWorkspaces', 'workspaceIds', 'tried');
        $this->resetValidation();
    }

    protected function findEntry(string $id): DelegatedAccess
    {
        return $this->provider->delegatedAccesses()->findOrFail($id);
    }

    public function render()
    {
        return $this->view()->title(__('delegated_access.title'));
    }
}; ?>

<section class="w-full">
    <x-pages::admin.layout :heading="__('delegated_access.admin.heading', ['provider' => $this->provider->name])" :subheading="__('delegated_access.admin.subheading', ['provider' => $this->provider->name])">
        <div class="mb-4 flex flex-wrap items-end justify-between gap-4">
            <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('admin.sign-in-providers')" wire:navigate>{{ __('admin.sign_in_providers.title') }}</flux:button>
            <flux:button icon="plus" wire:click="create" data-test="add-delegated-access">{{ __('delegated_access.admin.add') }}</flux:button>
        </div>

        @if ($this->entries->isNotEmpty() && $this->readiness['ready'] < $this->readiness['total'])
            <flux:callout variant="warning" icon="exclamation-triangle" class="mb-4" data-test="readiness">
                <flux:callout.text>
                    {{ trans_choice('delegated_access.admin.readiness', $this->readiness['total'], ['ready' => $this->readiness['ready'], 'total' => $this->readiness['total'], 'provider' => $this->provider->name]) }}
                </flux:callout.text>
            </flux:callout>
        @endif

        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('common.name') }}</flux:table.column>
                <flux:table.column>{{ __('delegated_access.admin.method') }}</flux:table.column>
                <flux:table.column>{{ __('delegated_access.admin.issues_tokens_for') }}</flux:table.column>
                <flux:table.column>{{ __('delegated_access.admin.used_by') }}</flux:table.column>
                <flux:table.column></flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($this->entries as $entry)
                    <flux:table.row :key="$entry->id">
                        <flux:table.cell>
                            <div class="font-medium">{{ $entry->name }}</div>
                            @if ($entry->description)
                                <flux:text size="sm">{{ $entry->description }}</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell><flux:badge size="sm">{{ $entry->method->label() }}</flux:badge></flux:table.cell>
                        <flux:table.cell class="max-w-xs whitespace-normal break-all">
                            @foreach ($entry->addressList() as $address)
                                <div class="font-mono text-xs">{{ $address }}</div>
                            @endforeach
                            @if ($entry->audience)
                                <div class="font-mono text-xs">{{ $entry->audience }}</div>
                            @endif
                            @if ($entry->scopes)
                                <div class="font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $entry->scopes }}</div>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @php($used = $this->usage[$entry->id] ?? 0)
                            <span class="{{ $used === 0 ? 'text-zinc-500 dark:text-zinc-400' : '' }}">{{ $used === 0 ? __('delegated_access.admin.not_used_yet') : trans_choice('delegated_access.admin.count_workflows', $used, ['count' => $used]) }}</span>
                        </flux:table.cell>
                        <flux:table.cell align="end">
                            <flux:button size="sm" variant="ghost" icon="pencil-square" wire:click="edit('{{ $entry->id }}')" :aria-label="__('common.edit')" />
                            <flux:button size="sm" variant="ghost" icon="trash" x-on:click="$confirm({{ \Illuminate\Support\Js::from(['title' => __('delegated_access.admin.delete_title'), 'message' => __('delegated_access.admin.delete_message', ['name' => $entry->name]), 'confirm' => __('common.delete'), 'danger' => true]) }}).then((ok) => ok && $wire.delete('{{ $entry->id }}'))"
                                :aria-label="__('common.delete')" />
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="5" class="text-center text-zinc-500">{{ __('delegated_access.admin.none_yet') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>

        <flux:text size="sm" class="mt-4">{{ __('delegated_access.admin.footnote', ['provider' => $this->provider->name]) }}</flux:text>

        <flux:modal name="delegated-access-form" class="md:w-xl">
            <form wire:submit="save" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ $editingId ? __('delegated_access.admin.edit') : __('delegated_access.admin.add') }}</flux:heading>
                    <flux:text class="mt-1">{{ __('delegated_access.admin.for_provider', ['provider' => $this->provider->name]) }}</flux:text>
                </div>

                <flux:input wire:model.live.debounce.300ms="name" :label="__('common.name')" :description="__('delegated_access.admin.name_help', ['name' => trim($name) !== '' ? trim($name) : __('delegated_access.admin.name_placeholder')])" required />
                <flux:input wire:model.live.debounce.300ms="description" :label="__('common.description')" :description="__('delegated_access.admin.description_help')" />

                <flux:radio.group wire:model.live="method" :label="__('delegated_access.admin.how_to_get_a_token')" data-test="method">
                    @foreach (DelegatedAccessMethod::cases() as $case)
                        <flux:radio :value="$case->value" :label="$case->label()" :description="$case->help()" />
                    @endforeach
                </flux:radio.group>

                @if (DelegatedAccessMethod::tryFrom($method)?->usesAudience())
                    <flux:input class="font-mono" wire:model.live.debounce.300ms="audience" :label="__('delegated_access.admin.audience')" :description="__('delegated_access.admin.audience_help')" placeholder="api://orders" required />
                    <flux:input class="font-mono" wire:model.live.debounce.300ms="resource" :label="__('delegated_access.admin.resource')" :description="__('delegated_access.admin.resource_help')" placeholder="https://orders.example.com" />
                @endif

                <flux:input class="font-mono" wire:model.live.debounce.300ms="scopes" :label="__('delegated_access.admin.scopes')" :description="match (DelegatedAccessMethod::tryFrom($method)) {
                    DelegatedAccessMethod::GoogleScopes => __('delegated_access.admin.scopes_help_google'),
                    DelegatedAccessMethod::TokenExchange => __('delegated_access.admin.scopes_help_exchange'),
                    default => __('delegated_access.admin.scopes_help'),
                }" />

                <flux:textarea class="font-mono" rows="2" wire:model.live.debounce.300ms="addresses" :label="__('delegated_access.admin.addresses')" :description="__('delegated_access.admin.addresses_help')" placeholder="https://graph.microsoft.com" required />

                <flux:field>
                    <flux:label>{{ __('delegated_access.admin.workspaces') }}</flux:label>
                    <flux:switch wire:model.live="allWorkspaces" :label="__('delegated_access.admin.all_workspaces')" />
                    @unless ($allWorkspaces)
                        <flux:checkbox.group wire:model.live="workspaceIds" class="mt-3">
                            @foreach ($this->workspaces as $workspaceId => $workspaceName)
                                <flux:checkbox :value="(string) $workspaceId" :label="$workspaceName" />
                            @endforeach
                        </flux:checkbox.group>
                    @endunless
                    <flux:error name="workspaceIds" />
                </flux:field>

                <div class="flex flex-wrap items-center gap-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                    <flux:button size="sm" wire:click="tryAsMe" data-test="try-as-me">{{ __('delegated_access.admin.try_as_me') }}</flux:button>
                    @if ($tried)
                        <flux:text size="sm" class="{{ $tried['ok'] ? 'text-green-700 dark:text-green-300' : 'text-red-700 dark:text-red-300' }}" data-test="try-result">{{ $tried['message'] }}</flux:text>
                    @else
                        <flux:text size="sm">{{ __('delegated_access.admin.try_help') }}</flux:text>
                    @endif
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">{{ __('common.cancel') }}</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary" data-test="save-delegated-access">{{ $editingId ? __('common.save') : __('delegated_access.admin.add') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    </x-pages::admin.layout>
</section>
