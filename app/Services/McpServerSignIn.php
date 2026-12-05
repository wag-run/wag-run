<?php

namespace App\Services;

use App\Engine\Nodes\Triggers\McpServerTrigger;
use App\Models\OidcProvider;
use App\Models\WorkflowTrigger;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Signing in to a workflow's MCP server that only members who sign in with
 * one sign-in provider may connect to, so that steps acting as the caller
 * can swap their sign-in for tokens through the provider's delegated access.
 *
 * Someone not yet signed in goes straight to that provider rather than the
 * usual sign-in page, when the client names the server in its authorization
 * request's "resource" parameter (RFC 8707), as MCP asks clients to. Without
 * it, people sign in as usual, and the server still checks the provider.
 */
class McpServerSignIn
{
    public function __construct(protected Router $router) {}

    /**
     * The provider a server's callers must sign in with. Null when the
     * server names none, or when that provider is gone or turned off.
     */
    public function providerForServer(WorkflowTrigger $trigger): ?OidcProvider
    {
        $providerId = McpServerTrigger::signInProvider($trigger->config());

        if ($providerId === null) {
            return null;
        }

        return OidcProvider::query()
            ->whereKey($providerId)
            ->where('organization_id', $trigger->workflow->workspace->organization_id)
            ->where('enabled', true)
            ->first();
    }

    /**
     * The provider to sign in with for this authorization request, if it is
     * for such a server.
     */
    public function providerFor(Request $request): ?OidcProvider
    {
        $resource = $request->query('resource');

        if (! $request->routeIs('passport.authorizations.authorize') || ! is_string($resource) || parse_url($resource, PHP_URL_HOST) !== $request->getHost()) {
            return null;
        }

        try {
            $route = $this->router->getRoutes()->match(Request::create($resource, 'POST'));
        } catch (HttpExceptionInterface) {
            return null;
        }

        $key = $route->parameter('key');

        if ($route->getName() !== 'mcp.servers.show' || ! is_string($key)) {
            return null;
        }

        $trigger = WorkflowTrigger::query()
            ->where('type', WorkflowTrigger::MCP)
            ->where('key', $key)
            ->with('workflow.workspace')
            ->first();

        return $trigger ? $this->providerForServer($trigger) : null;
    }
}
