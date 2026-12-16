<?php

namespace App\Http\Controllers\Workspaces;

use App\Http\Controllers\Controller;
use App\Models\Secret;
use App\Models\Workspace;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A workspace's secrets. Their values never go to the page: admins fetch
 * one on demand through reveal(), which audits it.
 */
class SecretsController extends Controller
{
    public function index(Request $request, Workspace $workspace): Response
    {
        return Inertia::render('workspaces/secrets', [
            'title' => __('common.secrets').' · '.$workspace->name,
            'canManage' => $request->user()->can('manage-secrets', $workspace),
            'canReveal' => $request->user()->can('reveal-secrets', $workspace),
            'secrets' => $workspace->secrets()->orderBy('key')->get()->map(fn (Secret $secret): array => [
                'id' => $secret->id,
                'key' => $secret->key,
                'description' => $secret->description,
                'updated' => $secret->updated_at?->diffForHumans(),
                'updateUrl' => route('workspaces.secrets.update', [$workspace, $secret->id]),
                'destroyUrl' => route('workspaces.secrets.destroy', [$workspace, $secret->id]),
                'revealUrl' => route('workspaces.secrets.reveal', [$workspace, $secret->id]),
            ])->values(),
            'storeUrl' => route('workspaces.secrets.store', $workspace),
        ]);
    }

    public function store(Request $request, Workspace $workspace): RedirectResponse
    {
        Gate::authorize('manage-secrets', $workspace);

        return $this->save($request, $workspace, null);
    }

    public function update(Request $request, Workspace $workspace, string $secret): RedirectResponse
    {
        Gate::authorize('manage-secrets', $workspace);

        return $this->save($request, $workspace, $workspace->secrets()->findOrFail($secret));
    }

    /**
     * Return a secret's value to an admin's browser, and audit the reveal.
     */
    public function reveal(Workspace $workspace, string $secret): JsonResponse
    {
        Gate::authorize('reveal-secrets', $workspace);

        $secret = $workspace->secrets()->findOrFail($secret);

        Audit::record('secret.revealed', $secret, $workspace);

        return response()->json(['value' => $secret->value]);
    }

    public function destroy(Workspace $workspace, string $secret): RedirectResponse
    {
        Gate::authorize('manage-secrets', $workspace);

        $secret = $workspace->secrets()->findOrFail($secret);
        $secret->delete();

        Audit::record('secret.deleted', $secret, $workspace);
        Inertia::flash('toast', ['text' => __('workspaces.secrets.secret_deleted')]);

        return back();
    }

    private function save(Request $request, Workspace $workspace, ?Secret $existing): RedirectResponse
    {
        $validated = $request->validate([
            'key' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z_][A-Za-z0-9_]*$/',
                Rule::unique('secrets', 'key')->where('workspace_id', $workspace->id)->ignore($existing?->id)],
            'value' => [$existing ? 'nullable' : 'required', 'string', 'max:65000'],
            'description' => ['nullable', 'string', 'max:255'],
        ], ['key.regex' => __('common.use_letters_numbers_and_underscores')]);

        $secret = $existing ?? new Secret;
        $secret->workspace_id = $workspace->id;
        $secret->key = $validated['key'];
        $secret->description = ($validated['description'] ?? null) ?: null;

        if (filled($validated['value'] ?? null)) {
            $secret->value = $validated['value'];
        }

        $valueChanged = $secret->isDirty('value');
        $secret->save();

        Audit::record($existing ? 'secret.updated' : 'secret.created', $secret, $workspace,
            $existing ? ['value_changed' => $valueChanged] : []);

        Inertia::flash('toast', ['text' => __('workspaces.secrets.secret_saved'), 'variant' => 'success']);

        return back();
    }
}
