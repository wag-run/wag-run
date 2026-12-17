<?php

namespace App\Http\Controllers\Settings;

use App\Services\ApiTokens;
use App\Services\WorkflowApi;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Preferences → MCP servers: the address of wag.run's own MCP server, and
 * the AI assistants the person connected through OAuth, each with what it
 * may do, so they can tell a full connection from one to workflows' tools.
 */
class McpServersController extends SettingsController
{
    public function edit(Request $request, ApiTokens $tokens): Response
    {
        return $this->render('settings/mcp-servers', __('settings.mcp_servers.title'), [
            'mcpUrl' => config('services.mcp_server_enabled') ? url('/mcp') : null,
            'apps' => $tokens->connectedApps($request->user())->map(fn (array $app): array => [
                'clientId' => $app['token']->client_id,
                'name' => $app['token']->client?->name,
                'connected' => $app['token']->created_at?->diffForHumans(),
                'access' => $this->access($app['scopes']),
                'disconnectUrl' => route('connected-apps.destroy', $app['token']->client_id),
            ])->values(),
        ]);
    }

    public function disconnect(Request $request, ApiTokens $tokens, string $client): RedirectResponse
    {
        $tokens->disconnect($request->user(), $client);

        Inertia::flash('toast', ['text' => __('settings.mcp_servers.app_disconnected')]);

        return back();
    }

    /**
     * What an app may do, from the scopes of its sign-ins.
     *
     * @param  list<string>  $scopes
     */
    private function access(array $scopes): ?string
    {
        return match (true) {
            in_array(WorkflowApi::SCOPE_MCP, $scopes, true) => (string) __('settings.mcp_servers.access_full'),
            in_array(WorkflowApi::SCOPE_MCP_SERVERS, $scopes, true) => (string) __('settings.mcp_servers.access_workflow_tools'),
            default => null,
        };
    }
}
