<?php

namespace App\Http\Controllers\Settings;

use App\Services\ApiTokens;
use App\Services\WorkflowApi;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ApiTokensController extends SettingsController
{
    public function edit(Request $request, ApiTokens $tokens): Response
    {
        $user = $request->user();

        return $this->render('settings/api-tokens', __('settings.api_tokens.title'), [
            'managedBy' => $user->isManaged() ? $user->managingOrganization->name : null,
            'apiUrl' => url('/api/v1'),
            'mcpUrl' => config('services.mcp_server_enabled') ? url('/mcp') : null,
            'scopes' => collect(WorkflowApi::personalTokenScopes())
                ->map(fn (string $description, string $scope): array => ['value' => $scope, 'description' => $description])
                ->values(),
            'defaultScopes' => [WorkflowApi::SCOPE_WORKFLOWS_READ, WorkflowApi::SCOPE_RUNS_READ],
            'tokens' => $tokens->personalTokens($user)->map(fn ($token): array => [
                'id' => $token->id,
                'name' => $token->name,
                'scopes' => implode(', ', $token->scopes),
                'created' => $token->created_at?->diffForHumans(),
                'expires' => $token->expires_at?->toFormattedDateString(),
                'revokeUrl' => route('api-tokens.destroy', $token->id),
            ])->values(),
            'apps' => $tokens->connectedApps($user)->map(fn ($token): array => [
                'clientId' => $token->client_id,
                'name' => $token->client?->name,
                'connected' => $token->created_at?->diffForHumans(),
                'disconnectUrl' => route('connected-apps.destroy', $token->client_id),
            ])->values(),
            'storeUrl' => route('api-tokens.store'),
        ]);
    }

    /**
     * Create a token and show it once, through flash data so it never
     * lands in the browser's history.
     */
    public function store(Request $request, ApiTokens $tokens): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string', 'in:'.implode(',', array_keys(WorkflowApi::personalTokenScopes()))],
        ]);

        Inertia::flash('plainToken', $tokens->create($request->user(), $validated['name'], $validated['scopes']));

        return back();
    }

    public function destroy(Request $request, ApiTokens $tokens, string $token): RedirectResponse
    {
        $tokens->revoke($request->user(), $token);

        Inertia::flash('toast', ['text' => __('settings.api_tokens.token_revoked')]);

        return back();
    }

    public function disconnect(Request $request, ApiTokens $tokens, string $client): RedirectResponse
    {
        $tokens->disconnect($request->user(), $client);

        Inertia::flash('toast', ['text' => __('settings.api_tokens.app_disconnected')]);

        return back();
    }
}
