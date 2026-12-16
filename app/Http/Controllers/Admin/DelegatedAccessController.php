<?php

namespace App\Http\Controllers\Admin;

use App\Enums\DelegatedAccessMethod;
use App\Models\DelegatedAccess;
use App\Models\OidcProvider;
use App\Models\Organization;
use App\Services\DelegatedTokens;
use App\Support\Audit;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use RuntimeException;

/**
 * The services runs may call as the members who sign in with one sign-in
 * provider: the allowlist workflow editors choose from ({@see DelegatedAccess}).
 * It is the Delegated access section of the provider's page.
 */
class DelegatedAccessController extends AdminController
{
    public function store(Request $request, string $provider): RedirectResponse
    {
        $this->authorizeAdmin();

        $provider = $this->findProvider($provider);
        $attributes = $this->validated($request, $provider, null);

        $firstForProvider = ! $provider->delegatesAccess();
        $entry = $provider->delegatedAccesses()->make();
        $entry->fill($attributes)->save();

        $this->audit('delegated_access.created', $entry, $provider);

        Inertia::flash('toast', ['text' => $firstForProvider
            ? __('delegated_access.admin.saved_first', ['provider' => $provider->name])
            : __('delegated_access.admin.saved'), 'variant' => 'success']);

        return back();
    }

    public function update(Request $request, string $provider, string $entry): RedirectResponse
    {
        $this->authorizeAdmin();

        $provider = $this->findProvider($provider);
        $entry = $provider->delegatedAccesses()->findOrFail($entry);

        $entry->fill($this->validated($request, $provider, $entry->id))->save();

        $this->audit('delegated_access.updated', $entry, $provider);

        Inertia::flash('toast', ['text' => __('delegated_access.admin.saved'), 'variant' => 'success']);

        return back();
    }

    public function destroy(DelegatedTokens $tokens, string $provider, string $entry): RedirectResponse
    {
        $this->authorizeAdmin();

        $provider = $this->findProvider($provider);
        $entry = $provider->delegatedAccesses()->findOrFail($entry);
        $entry->delete();
        Audit::record('delegated_access.deleted', $entry, metadata: ['provider' => $provider->name], label: $entry->name);

        if (! $provider->delegatesAccess()) {
            $tokens->forget($provider);
        }

        Inertia::flash('toast', ['text' => __('delegated_access.admin.deleted')]);

        return back();
    }

    /**
     * Get a token for the form's settings as the admin, so they can check
     * them before editors rely on them. Nothing is saved or kept; what it
     * got shows once, in the dialog.
     */
    public function tryAsMe(Request $request, DelegatedTokens $tokens, string $provider): RedirectResponse
    {
        $this->authorizeAdmin();

        $provider = $this->findProvider($provider);
        $editingId = $provider->delegatedAccesses()->find((string) $request->input('editingId'))?->id;
        $entry = $provider->delegatedAccesses()->make($this->validated($request, $provider, $editingId));
        $entry->setRelation('provider', $provider);

        try {
            $result = $tokens->tryAs($entry, Auth::user());
            $tried = ['ok' => true, 'message' => __('delegated_access.admin.try_worked', [
                'minutes' => max(1, intdiv($result['expires_in'], 60)),
                'scopes' => $result['scope'] ?? $entry->scopes ?? '',
            ])];
        } catch (RuntimeException $exception) {
            $tried = ['ok' => false, 'message' => $exception->getMessage()];
        }

        Inertia::flash('tried', $tried);

        return back();
    }

    /**
     * Validate the form and give the entry's attributes.
     *
     * @return array<string, mixed>
     */
    protected function validated(Request $request, OidcProvider $provider, ?string $editingId): array
    {
        $method = DelegatedAccessMethod::tryFrom((string) $request->input('method'));
        $allWorkspaces = $request->boolean('allWorkspaces');
        $workspaces = Organization::current()->workspaces()->pluck('id')->map(fn ($id) => (string) $id)->all();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('delegated_accesses', 'name')->where('oidc_provider_id', $provider->id)->ignore($editingId)],
            'description' => ['nullable', 'string', 'max:255'],
            'method' => ['required', Rule::enum(DelegatedAccessMethod::class)],
            'scopes' => [$method?->usesAudience() ? 'nullable' : 'required', 'string', 'max:2000'],
            'audience' => [$method?->usesAudience() ? 'required' : 'nullable', 'string', 'max:255'],
            'resource' => ['nullable', 'url', 'max:255'],
            'addresses' => ['required', 'string', 'max:2000', function (string $attribute, mixed $value, Closure $fail) {
                foreach (preg_split('/\s+/', trim((string) $value), flags: PREG_SPLIT_NO_EMPTY) ?: [] as $address) {
                    if (($problem = DelegatedAccess::addressProblem($address)) !== null) {
                        $fail($problem);
                    }
                }
            }],
            'workspaceIds' => [$allWorkspaces ? 'nullable' : 'required', 'array'],
            'workspaceIds.*' => [Rule::in($workspaces)],
        ]);

        $method = DelegatedAccessMethod::from($validated['method']);

        return [
            'name' => trim($validated['name']),
            'description' => trim((string) ($validated['description'] ?? '')) ?: null,
            'method' => $method,
            'scopes' => trim((string) preg_replace('/\s+/', ' ', (string) ($validated['scopes'] ?? ''))) ?: null,
            'audience' => $method->usesAudience() ? (trim((string) ($validated['audience'] ?? '')) ?: null) : null,
            'resource' => $method->usesAudience() ? (trim((string) ($validated['resource'] ?? '')) ?: null) : null,
            'addresses' => implode("\n", preg_split('/\s+/', trim($validated['addresses']), flags: PREG_SPLIT_NO_EMPTY) ?: []),
            'workspace_ids' => $allWorkspaces ? null : array_values(array_map('intval', $validated['workspaceIds'] ?? [])),
        ];
    }

    private function audit(string $action, DelegatedAccess $entry, OidcProvider $provider): void
    {
        Audit::record($action, $entry, metadata: array_filter([
            'provider' => $provider->name,
            'method' => $entry->method->value,
            'scopes' => $entry->scopes,
            'audience' => $entry->audience,
        ]), label: $entry->name);
    }

    protected function findProvider(string $id): OidcProvider
    {
        return Organization::current()->oidcProviders()->findOrFail($id);
    }
}
