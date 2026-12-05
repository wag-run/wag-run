<?php

namespace App\Http\Controllers;

use App\Engine\Nodes\Triggers\McpServerTrigger;
use App\Enums\WorkspaceRole;
use App\Mcp\Servers\WorkflowMcpServer;
use App\Models\OidcIdentity;
use App\Models\User;
use App\Models\WorkflowTrigger;
use App\Services\McpServerSignIn;
use App\Services\WorkflowApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Mcp\Server\Transport\HttpTransport;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves the MCP server a workflow publishes through its MCP server
 * trigger, at the trigger's own address.
 *
 * Who may connect is the trigger's choice:
 *
 * - Members: the caller signs in to wag.run through OAuth, as with the
 *   app's own MCP server, or sends a personal access token. As with a
 *   form for members, anyone in the workspace but a guest may call: the
 *   workflow's author chose to offer it. Their runs show them as
 *   the person who started them.
 * - Members who sign in with one sign-in provider: as above, and only
 *   members whose account signs in with that provider, so steps can act as
 *   them through its delegated access ({@see McpServerSignIn}).
 * - A token: the caller sends one of the workspace's secrets as a bearer
 *   token. Nobody started the run.
 * - Anyone: the address is the secret. Nobody started the run.
 *
 * A sign-in for one of these servers gets the "mcp:servers" scope, which
 * calls workflows' tools but can't manage wag.run through the app's own
 * MCP server or the API.
 */
class McpServerController extends Controller
{
    public function __construct(protected McpServerSignIn $signIn) {}

    public function __invoke(Request $request, string $key): Response
    {
        $trigger = WorkflowTrigger::query()
            ->where('type', WorkflowTrigger::MCP)
            ->where('key', $key)
            ->with('workflow.publishedVersion', 'workflow.workspace')
            ->first();

        abort_unless($trigger && $trigger->workflow->publishedVersion, 404);

        $config = $trigger->config();
        $access = $config['access'] ?? McpServerTrigger::MEMBERS;
        $caller = null;

        if ($access === McpServerTrigger::TOKEN) {
            $secret = $trigger->workflow->workspace->secrets()->where('key', $config['secret'] ?? '')->first()?->value;
            $sent = (string) $request->bearerToken();

            if (blank($secret) || $sent === '' || ! hash_equals((string) $secret, $sent)) {
                return $this->refused(401, __('mcp_servers.token_missing_or_wrong'), 'Bearer realm="mcp", error="invalid_token"');
            }
        } elseif ($access !== McpServerTrigger::ANYONE) {
            $caller = Auth::guard('api')->user();
            $metadata = route('mcp.servers.protected-resource', $key);

            if (! $caller instanceof User) {
                return $this->refused(401, __('mcp_servers.sign_in_to_connect'), 'Bearer realm="mcp", resource_metadata="'.$metadata.'", scope="'.WorkflowApi::SCOPE_MCP_SERVERS.'"');
            }

            if (! array_any([WorkflowApi::SCOPE_MCP_SERVERS, WorkflowApi::SCOPE_MCP, WorkflowApi::SCOPE_RUNS_WRITE], fn (string $scope) => $caller->tokenCan($scope))) {
                return $this->refused(403, __('api.token_missing_scope', ['scope' => WorkflowApi::SCOPE_MCP_SERVERS]), 'Bearer realm="mcp", error="insufficient_scope", resource_metadata="'.$metadata.'", scope="'.WorkflowApi::SCOPE_MCP_SERVERS.'"');
            }

            $workspace = $trigger->workflow->workspace;
            $role = $caller->roleIn($workspace);

            // Checked against the workspace's own organization: a token request has no current one.
            if (! $caller->isActiveIn($workspace->organization_id) || $role === null || $role === WorkspaceRole::Guest) {
                return $this->refused(403, __('mcp_servers.not_allowed_to_use_this_server'));
            }

            if (McpServerTrigger::signInProvider($config) !== null) {
                $provider = $this->signIn->providerForServer($trigger);

                if ($provider === null) {
                    return $this->refused(403, __('mcp_servers.sign_in_provider_is_gone'));
                }

                if (! OidcIdentity::query()->where('oidc_provider_id', $provider->id)->where('user_id', $caller->id)->exists()) {
                    return $this->refused(403, __('mcp_servers.only_for_members_who_sign_in_with', ['name' => $provider->name]));
                }
            }
        }

        $transport = new HttpTransport($request);

        app()->make(WorkflowMcpServer::class, ['transport' => $transport, 'trigger' => $trigger, 'caller' => $caller])->start();

        return $transport->run();
    }

    protected function refused(int $status, string $message, ?string $challenge = null): JsonResponse
    {
        return response()->json(['message' => $message], $status, $challenge === null ? [] : ['WWW-Authenticate' => $challenge]);
    }
}
