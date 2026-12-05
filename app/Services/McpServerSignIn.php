<?php

namespace App\Services;

use App\Credentials\Types\OidcExchange;
use App\Engine\Nodes\Triggers\McpServerTrigger;
use App\Models\Credential;
use App\Models\OidcProvider;
use App\Models\WorkflowTrigger;
use App\Models\Workspace;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Signing in to a workflow's MCP server that only members who use one of
 * the workspace's OIDC token exchange credentials may connect to.
 *
 * Such a server lets in only members whose account signs in with that
 * credential's provider, so that the credential can swap their sign-in for
 * tokens to other systems. Someone not yet signed in goes straight to that
 * provider rather than the usual sign-in page, when the client names the
 * server in its authorization request's "resource" parameter (RFC 8707),
 * as MCP asks clients to. Without it, people sign in as usual, and the
 * server still checks the provider.
 */
class McpServerSignIn
{
    public function __construct(protected Router $router) {}

    /**
     * The workspace's OIDC token exchange credentials whose provider is turned
     * on, to offer a server to: id => description.
     *
     * @return array<string, string>
     */
    public function oidcExchanges(Workspace $workspace): array
    {
        $providers = $workspace->organization->oidcProviders()->where('enabled', true)->pluck('id')->map(fn (mixed $id) => (string) $id)->all();

        return $workspace->credentials()
            ->where('type', OidcExchange::KEY)
            ->orderBy('description')
            ->get()
            ->filter(fn (Credential $credential) => in_array((string) ($credential->config['provider'] ?? ''), $providers, true))
            ->mapWithKeys(fn (Credential $credential) => [$credential->id => $credential->description])
            ->all();
    }

    /**
     * The provider a server's callers must sign in with: that of the
     * OIDC token exchange credential the server is for. Null when the server
     * isn't for one, or when the credential or its provider is gone or
     * turned off.
     */
    public function providerForServer(WorkflowTrigger $trigger): ?OidcProvider
    {
        $credentialId = McpServerTrigger::oidcExchange($trigger->config());

        if ($credentialId === null) {
            return null;
        }

        $workspace = $trigger->workflow->workspace;

        $credential = Credential::query()
            ->whereKey($credentialId)
            ->where('workspace_id', $workspace->id)
            ->where('type', OidcExchange::KEY)
            ->first();

        $providerId = $credential?->config['provider'] ?? null;

        if (! is_scalar($providerId) || (string) $providerId === '') {
            return null;
        }

        return OidcProvider::query()
            ->whereKey((string) $providerId)
            ->where('organization_id', $workspace->organization_id)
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
