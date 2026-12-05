<?php

namespace App\Services;

use App\Credentials\HttpAuthenticator;
use App\Credentials\OAuthCredentialType;
use App\Credentials\Types\McpOAuth;
use App\Models\Credential;
use App\Models\DelegatedAccess;
use App\Models\Execution;
use App\Models\Workspace;
use App\Support\GuardedMcpTransport;
use App\Support\RunChain;
use Closure;
use Illuminate\Http\Client\PendingRequest;
use Laravel\Mcp\Client;
use Laravel\Mcp\Client\Exceptions\AuthorizationRequiredException;
use Laravel\Mcp\Client\Exceptions\TimeoutException;
use Laravel\Mcp\Client\Exceptions\TransportException;
use Laravel\Mcp\Client\Primitives\Tool;
use Laravel\Mcp\Exceptions\ClientException;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Exceptions\SessionExpiredException;
use Laravel\Mcp\Schema\Implementation;
use RuntimeException;
use Throwable;

/**
 * Talks to remote MCP servers over streamable HTTP, for the MCP tool call
 * node and for listing a server's tools in the editor.
 *
 * Every request passes the network guard with the workspace's allowlist, and
 * carries the authentication of a workspace setting: an API token, HTTP basic,
 * or an OAuth connection, whose access token is refreshed first if needed. An
 * MCP server (OAuth) setting's token only goes to the host of its own server.
 */
class McpServers
{
    /**
     * The most tools listed for the editor.
     */
    public const MAX_TOOLS = 500;

    public function __construct(protected OAuthConnections $connections) {}

    /**
     * A client for the server at $url, not yet connected.
     *
     * @param  Execution|null  $execution  the run calling the server, so a call to this install counts towards the run chain
     *
     * @throws RuntimeException when the URL isn't http(s) or the setting can't authenticate an HTTP request
     */
    public function client(Workspace $workspace, string $url, ?Credential $credential, float $timeout = 30, ?Execution $execution = null): Client
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new RuntimeException(__('network.only_http_and_https_urls'));
        }

        if ($credential?->credentialType() instanceof McpOAuth) {
            $expected = strtolower((string) parse_url(McpOAuth::serverUrl($credential->config), PHP_URL_HOST));

            if ($expected !== $host) {
                throw new RuntimeException(__('credentials.mcp_oauth.wrong_server', ['name' => $credential->description, 'expected' => $expected, 'host' => $host]));
            }
        }

        if ($credential?->type === DelegatedAccess::CREDENTIAL_TYPE && ! DelegatedAccess::urlMatches(array_values(array_filter((array) ($credential->config['addresses'] ?? []), 'is_string')), $url)) {
            throw new RuntimeException(__('delegated_access.errors.address_not_allowed', ['url' => $url]));
        }

        $authenticate = $this->authenticator($credential);

        $transport = new GuardedMcpTransport($url, function (PendingRequest $request) use ($workspace, $authenticate, $host, $execution): PendingRequest {
            $request = $authenticate($request->guarded($workspace));

            return $execution && RunChain::isOwnHost($host)
                ? $request->withHeaders([RunChain::HEADER => RunChain::headerFor($execution)])
                : $request;
        });

        return (new Client($transport, new Implementation(name: (string) config('app.name'), version: '1.0.0')))
            ->withTimeout(max(1, $timeout));
    }

    /**
     * The tools the server at $url offers, by name.
     *
     * @return array<string, Tool>
     *
     * @throws RuntimeException with a message for people when the server can't be reached or refuses
     */
    public function tools(Workspace $workspace, string $url, ?Credential $credential): array
    {
        $client = null;

        try {
            $client = $this->client($workspace, $url, $credential, 20)->connect();

            return $client->tools(self::MAX_TOOLS)->all();
        } catch (Throwable $e) {
            throw new RuntimeException($this->describe($e, $url), previous: $e);
        } finally {
            $this->disconnect($client);
        }
    }

    /**
     * End the session with the server, ignoring a server that has gone.
     */
    public function disconnect(?Client $client): void
    {
        try {
            $client?->disconnect();
        } catch (Throwable) {
            //
        }
    }

    /**
     * What went wrong talking to the server, for people: why the server
     * refused, or what it said.
     */
    public function describe(Throwable $e, string $url): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);

        return match (true) {
            $e instanceof AuthorizationRequiredException => __('nodes.mcp_tool.server_needs_authorization', ['host' => $host]),
            $e instanceof TimeoutException => __('nodes.mcp_tool.server_timed_out', ['host' => $host]),
            $e instanceof JsonRpcException => __('nodes.mcp_tool.server_returned_an_error', ['message' => $e->getMessage()]),
            $e instanceof TransportException, $e instanceof ClientException => __('nodes.mcp_tool.could_not_talk_to_the_server', ['message' => $e->getMessage()]),
            default => $e->getMessage(),
        };
    }

    /**
     * Whether trying again later might work: the server timed out, could
     * not be reached, failed on its side, or forgot the session. A server
     * that refused the request or answered with an error is not retried.
     */
    public function isRetryable(Throwable $e): bool
    {
        return $e instanceof TimeoutException
            || $e instanceof SessionExpiredException
            || $e::class === ClientException::class;
    }

    /**
     * How a request gets the setting's authentication.
     *
     * @return Closure(PendingRequest): PendingRequest
     *
     * @throws RuntimeException
     */
    protected function authenticator(?Credential $credential): Closure
    {
        if (! $credential) {
            return fn (PendingRequest $request) => $request;
        }

        $type = $credential->credentialType();

        if (! $type instanceof HttpAuthenticator) {
            throw new RuntimeException(__('nodes.http_request.credential_cannot_be_used_for_http', ['name' => $credential->description]));
        }

        $config = $type instanceof OAuthCredentialType
            ? [...$credential->config, 'access_token' => $this->connections->accessToken($credential)]
            : $credential->config;

        return fn (PendingRequest $request) => $type->authenticate($request, $config);
    }
}
