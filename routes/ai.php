<?php

use App\Http\Controllers\McpServerController;
use App\Http\Middleware\EnsureUserIsActive;
use App\Mcp\Servers\WorkflowServer;
use App\Services\WorkflowApi;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Middleware\ReorderJsonAccept;
use Laravel\Mcp\Server\Middleware\ValidateMcpHeaders;
use Laravel\Mcp\Server\Middleware\ValidateOrigin;

/*
 * The MCP server. MCP clients such as Claude connect through OAuth: they
 * register themselves, then the person approves them on a consent page.
 * A personal access token works too, as a bearer token.
 *
 * Each workflow with an MCP server trigger is served as an MCP server of its
 * own, at the trigger's address.
 *
 * MCP_SERVER_ENABLED=false turns all of it off: no MCP endpoint, discovery
 * or client registration routes are registered.
 */
if (! config('services.mcp_server_enabled')) {
    return;
}

// A workflow's own MCP server, published through its MCP server trigger.
// Its sign-in asks for a scope that calls workflows' tools and can't manage
// wag.run. This is declared before Mcp::oauthRoutes(), whose catch-all
// would otherwise answer for it.
Route::get('.well-known/oauth-protected-resource/mcp/s/{key}', fn (string $key) => response()->json([
    'resource' => url('/mcp/s/'.$key),
    'authorization_servers' => [config('mcp.authorization_server') ?? url('/')],
    'scopes_supported' => [WorkflowApi::SCOPE_MCP_SERVERS],
]))->name('mcp.servers.protected-resource');

Route::match(['get', 'delete'], 'mcp/s/{key}', fn () => response('', 405)->header('Allow', 'POST'))
    ->middleware(ValidateOrigin::class);

Route::post('mcp/s/{key}', McpServerController::class)
    ->middleware([ValidateOrigin::class, ReorderJsonAccept::class, ValidateMcpHeaders::class, 'throttle:120,1'])
    ->name('mcp.servers.show');

// Client registration is public by design (RFC 7591), and each one creates
// an OAuth client, so limit how often it can be called.
Route::middleware('throttle:10,1')->group(function () {
    Mcp::oauthRoutes();
});

Mcp::web('/mcp', WorkflowServer::class)
    ->middleware(['auth:api', EnsureUserIsActive::class, 'throttle:120,1'])
    ->name('mcp');
