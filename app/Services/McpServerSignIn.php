<?php

namespace App\Services;

use App\Engine\Nodes\Triggers\McpServerTrigger;
use App\Models\OidcProvider;
use App\Models\WorkflowTrigger;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Sends someone who isn't signed in straight to a sign-in provider when an
 * MCP client asks them to authorize it for a workflow's MCP server that
 * only members who sign in with that provider may use, instead of to the
 * usual sign-in page.
 *
 * Clients name the server they want access to in the authorization
 * request's "resource" parameter (RFC 8707), as MCP asks them to. Without
 * it, people sign in as usual, and the server still checks the provider.
 */
class McpServerSignIn
{
    public function __construct(protected Router $router) {}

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

        $providerId = $trigger ? McpServerTrigger::signInProvider($trigger->config()) : null;

        if ($providerId === null) {
            return null;
        }

        return OidcProvider::query()
            ->whereKey($providerId)
            ->where('organization_id', $trigger->workflow->workspace->organization_id)
            ->where('enabled', true)
            ->first();
    }
}
