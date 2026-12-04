<?php

namespace App\Services;

use App\Credentials\OAuthCredentialType;
use App\Engine\Graph\GraphNode;
use App\Enums\WorkspacePermission;
use App\Models\Credential;
use App\Models\PersonalConnection;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Support\Audit;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Connects OAuth authentication settings and keeps their tokens fresh.
 *
 * Connecting is the authorization code flow with PKCE. It starts from a
 * saved setting (to connect it or connect it again), or, for a provider
 * whose app is set up in the environment such as GitHub, as a new account:
 * from the Authentication page's Connect button or from a node's account
 * field in the editor. A new account's setting is created only once the
 * provider approves, described by the account, such as "GitHub (octocat)",
 * and, from a node, filled into that node.
 *
 * A setting each person connects for themselves is connected the same way,
 * from Preferences › Connections, by anyone in its workspace. Their tokens
 * go on their own {@see PersonalConnection}, never on the setting.
 *
 * The session only holds the attempt: who started it, where, and the PKCE
 * verifier. Client secrets never leave the setting or the environment.
 */
class OAuthConnections
{
    protected const SESSION_KEY = 'oauth_connections';

    /**
     * Seconds before an access token expires that it counts as expired.
     */
    protected const EXPIRY_MARGIN = 60;

    public function __construct(protected Workflows $workflows) {}

    /**
     * Start connecting a saved setting: remember the attempt and return the
     * provider's consent page to send the person to.
     */
    public function begin(Credential $credential, User $user): string
    {
        $type = $this->typeOf($credential);
        $type->prepareConnection($credential);

        return $this->start($type, $credential->workspace, $user, $credential->config, ['credential_id' => $credential->id]);
    }

    /**
     * Start connecting a person's own account to a setting each person
     * connects for themselves. On success their tokens are kept for them
     * alone, and they go back to Preferences › Connections.
     *
     * @throws RuntimeException when the setting is not one people connect themselves
     */
    public function beginForPerson(Credential $credential, User $user): string
    {
        if (! $credential->per_person) {
            throw new RuntimeException(__('connections.not_a_personal_setting', ['name' => $credential->description]));
        }

        $type = $this->typeOf($credential);
        $type->prepareConnection($credential);

        return $this->start($type, $credential->workspace, $user, $credential->config, ['credential_id' => $credential->id, 'personal' => true]);
    }

    /**
     * Start connecting a new account of $type from the workspace's
     * Authentication page. On success the new setting is listed there.
     */
    public function beginForWorkspace(OAuthCredentialType $type, Workspace $workspace, User $user): string
    {
        return $this->start($type, $workspace, $user, [], []);
    }

    /**
     * Start connecting a new account of $type for a node's account field. On
     * success the new setting is filled into that field.
     */
    public function beginForNode(OAuthCredentialType $type, Workflow $workflow, string $nodeId, string $field, User $user): string
    {
        return $this->start($type, $workflow->workspace, $user, [], [
            'workflow_id' => $workflow->id,
            'node_id' => $nodeId,
            'field' => $field,
        ]);
    }

    /**
     * Where to send the person back to after the callback with this state:
     * the node they started from, the workspace's Authentication page, or
     * the dashboard when the attempt is unknown.
     */
    public function returnUrl(string $state): string
    {
        $pending = session()->get(self::SESSION_KEY.'.'.$state);
        $workspace = is_array($pending) ? Workspace::query()->whereKey($pending['workspace_id'])->first() : null;

        if (! $workspace) {
            return route('dashboard');
        }

        if ($pending['personal'] ?? false) {
            return route('connections.edit');
        }

        $workflow = isset($pending['workflow_id']) ? $workspace->workflows()->whereKey($pending['workflow_id'])->first() : null;

        return $workflow
            ? route('workspaces.workflows.edit', [$workspace, $workflow])
            : route('workspaces.credentials', $workspace);
    }

    /**
     * Finish connecting: check the provider's callback, swap its code for
     * tokens and save them, on the setting the attempt started from or on a
     * new one. An attempt started from a node fills the new setting into
     * it, and flashes the node's id as "editor_select_node".
     *
     * @throws RuntimeException when the attempt is unknown, expired or no longer allowed, the person declined, or the provider refused the code
     */
    public function complete(string $typeKey, Request $request, User $user): Credential
    {
        $pending = session()->pull(self::SESSION_KEY.'.'.$request->query('state', ''));
        $workspace = is_array($pending) ? Workspace::query()->whereKey($pending['workspace_id'])->first() : null;

        if (! $workspace || $pending['user_id'] !== $user->id || $pending['expires_at'] < now()->getTimestamp() || $pending['type'] !== $typeKey) {
            throw new RuntimeException(__('oauth.connection_attempt_expired'));
        }

        $personal = (bool) ($pending['personal'] ?? false);

        if ($personal ? $user->roleIn($workspace) === null : ! $user->hasWorkspacePermission($workspace, WorkspacePermission::ManageCredentials)) {
            throw new RuntimeException(__('oauth.not_allowed_to_connect'));
        }

        if (filled($request->query('error'))) {
            throw new RuntimeException(__('oauth.provider_declined', ['message' => (string) ($request->query('error_description') ?: $request->query('error'))]));
        }

        if ($personal) {
            return $this->completeForPerson($workspace, $pending, $typeKey, $request, $user);
        }

        $credential = isset($pending['credential_id'])
            ? $workspace->credentials()->whereKey($pending['credential_id'])->first()
            : (new Credential(['type' => $typeKey, 'config' => []]))->setRelation('workspace', $workspace);

        if (! $credential || $credential->type !== $typeKey) {
            throw new RuntimeException(__('oauth.connection_attempt_expired'));
        }

        $credential->workspace_id = $workspace->id;
        $type = $this->typeOf($credential);
        $tokens = $this->requestTokens($credential, [
            'grant_type' => 'authorization_code',
            'code' => (string) $request->query('code', ''),
            'redirect_uri' => $type->callbackUrl(),
            'code_verifier' => $pending['verifier'],
        ]);

        try {
            $account = $type->accountName($tokens['access_token']);
        } catch (Throwable) {
            $account = null;
        }

        $created = ! $credential->exists;

        if ($created) {
            $credential->description = $this->freeDescription($workspace, filled($account) ? "{$type->label()} ({$account})" : $type->label());
        }

        $credential->config = [...$credential->config, ...$this->connection($tokens, null), 'account' => $account];
        $credential->save();

        if ($created) {
            Audit::record('credential.created', $credential, $workspace, ['type' => $credential->type]);
        }

        Audit::record('credential.connected', $credential, $workspace, ['type' => $credential->type, 'account' => $account]);

        if (isset($pending['workflow_id'])) {
            $this->fillIntoNode($workspace, $pending, $credential);
        }

        return $credential;
    }

    /**
     * Finish connecting a person's own account: swap the code for tokens
     * and keep them on that person's connection to the setting.
     *
     * @param  array<string, mixed>  $pending
     *
     * @throws RuntimeException
     */
    protected function completeForPerson(Workspace $workspace, array $pending, string $typeKey, Request $request, User $user): Credential
    {
        $credential = $workspace->credentials()->whereKey($pending['credential_id'] ?? '')->first();

        if (! $credential || $credential->type !== $typeKey || ! $credential->per_person) {
            throw new RuntimeException(__('oauth.connection_attempt_expired'));
        }

        $type = $this->typeOf($credential);
        $tokens = $this->requestTokens($credential, [
            'grant_type' => 'authorization_code',
            'code' => (string) $request->query('code', ''),
            'redirect_uri' => $type->callbackUrl(),
            'code_verifier' => $pending['verifier'],
        ]);

        try {
            $account = $type->accountName($tokens['access_token']);
        } catch (Throwable) {
            $account = null;
        }

        PersonalConnection::query()->updateOrCreate(
            ['credential_id' => $credential->id, 'user_id' => $user->id],
            ['config' => [...$this->connection($tokens, null), 'account' => $account]],
        );

        Audit::record('credential.person_connected', $credential, $workspace, ['type' => $credential->type, 'account' => $account]);

        return $credential;
    }

    /**
     * @param  array<string, mixed>  $config  the setting's config, for a provider configured on it
     * @param  array<string, mixed>  $attempt  where the attempt started: credential_id, or workflow_id, node_id and field
     */
    protected function start(OAuthCredentialType $type, Workspace $workspace, User $user, array $config, array $attempt): string
    {
        $state = Str::random(40);
        $verifier = Str::random(64);

        session()->put(self::SESSION_KEY.'.'.$state, [
            ...$attempt,
            'type' => $type->key(),
            'workspace_id' => $workspace->id,
            'user_id' => $user->id,
            'verifier' => $verifier,
            'expires_at' => now()->addMinutes(10)->getTimestamp(),
        ]);

        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $type->clientId($config),
            'redirect_uri' => $type->callbackUrl(),
            'scope' => implode(' ', $type->scopes($config)),
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            ...$type->authorizeParameters(),
            ...$type->requestParameters($config),
        ]);
        $url = $type->authorizeUrl($config);

        return $url.(str_contains($url, '?') ? '&' : '?').$query;
    }

    /**
     * Set the node's account field to the new setting, if the node is still
     * in the draft, and have the editor open it.
     *
     * @param  array<string, mixed>  $pending
     */
    protected function fillIntoNode(Workspace $workspace, array $pending, Credential $credential): void
    {
        $workflow = $workspace->workflows()->whereKey($pending['workflow_id'])->first();
        $graph = $workflow?->draft();

        if (! $workflow || ! $graph || ! $graph->has($pending['node_id'])) {
            return;
        }

        $node = $graph->node($pending['node_id']);
        $this->workflows->saveDraft($workflow, $graph->withNode(new GraphNode(
            $node->id, $node->type, $node->name, [...$node->config, $pending['field'] => $credential->id], $node->retry, $node->position, $node->errorPath, $node->waitForAll, $node->masking,
        )));

        session()->flash('editor_select_node', $node->id);
    }

    /**
     * $base as a description that is free in the workspace, with (2), (3)
     * and so on added when it is taken.
     */
    protected function freeDescription(Workspace $workspace, string $base): string
    {
        $description = $base;

        for ($suffix = 2; $workspace->credentials()->where('description', $description)->exists(); $suffix++) {
            $description = "{$base} ({$suffix})";
        }

        return $description;
    }

    /**
     * A working access token for a connected setting, refreshed first when
     * it has expired or is about to.
     *
     * @throws RuntimeException when the setting isn't connected or the refresh fails
     */
    public function accessToken(Credential $credential): string
    {
        if ($credential->person !== null) {
            return (string) $this->freshen($credential, $credential->person)->config['access_token'];
        }

        if (! OAuthCredentialType::isConnected($credential)) {
            throw new RuntimeException(__('oauth.not_connected', ['name' => $credential->description]));
        }

        if ($this->expiring($credential) && filled($credential->config['refresh_token'] ?? null)) {
            Cache::lock('oauth-refresh:'.$credential->id, 30)->block(15, function () use ($credential) {
                $credential->refresh();

                if ($this->expiring($credential)) {
                    $tokens = $this->requestTokens($credential, [
                        'grant_type' => 'refresh_token',
                        'refresh_token' => $credential->config['refresh_token'],
                    ]);

                    $credential->config = [...$credential->config, ...$this->connection($tokens, $credential->config['refresh_token'])];
                    $credential->save();
                }
            });
        }

        return (string) $credential->config['access_token'];
    }

    /**
     * A person's connection to a setting with a working access token,
     * refreshed first when it has expired or is about to.
     *
     * @throws RuntimeException when the connection has no token or the refresh fails
     */
    public function freshen(Credential $credential, PersonalConnection $connection): PersonalConnection
    {
        if (blank($connection->config['access_token'] ?? null)) {
            throw new RuntimeException(__('oauth.not_connected', ['name' => $credential->description]));
        }

        if ($this->expiringAt($connection->config['expires_at'] ?? null) && filled($connection->config['refresh_token'] ?? null)) {
            Cache::lock('oauth-refresh:personal:'.$connection->id, 30)->block(15, function () use ($credential, $connection) {
                $connection->refresh();

                if ($this->expiringAt($connection->config['expires_at'] ?? null)) {
                    $tokens = $this->requestTokens($credential, [
                        'grant_type' => 'refresh_token',
                        'refresh_token' => $connection->config['refresh_token'],
                    ]);

                    $connection->config = [...$connection->config, ...$this->connection($tokens, $connection->config['refresh_token'])];
                    $connection->save();
                }
            });
        }

        return $connection;
    }

    protected function expiring(Credential $credential): bool
    {
        return $this->expiringAt($credential->config['expires_at'] ?? null);
    }

    protected function expiringAt(mixed $expiresAt): bool
    {
        return is_int($expiresAt) && $expiresAt - self::EXPIRY_MARGIN <= now()->getTimestamp();
    }

    /**
     * @param  array<string, mixed>  $tokens  the provider's token response
     * @return array<string, mixed>
     */
    protected function connection(array $tokens, ?string $previousRefreshToken): array
    {
        $expiresIn = $tokens['expires_in'] ?? null;

        return [
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'] ?? $previousRefreshToken,
            'expires_at' => is_numeric($expiresIn) ? now()->getTimestamp() + (int) $expiresIn : null,
            'scopes' => $tokens['scope'] ?? null,
        ];
    }

    /**
     * Ask the provider's token endpoint for tokens. A public client, with
     * no client secret, sends none.
     *
     * @param  array<string, string>  $parameters
     * @return array<string, mixed>
     *
     * @throws RuntimeException
     */
    protected function requestTokens(Credential $credential, array $parameters): array
    {
        $type = $this->typeOf($credential);
        $url = $type->tokenUrl($credential->config);
        $request = Http::asForm()->acceptJson()->timeout(30);

        if ($type->hasUserUrls()) {
            $request->guarded($credential->workspace)->withoutRedirecting();
        }

        try {
            $response = $request->post($url, array_filter([
                ...$parameters,
                ...$type->requestParameters($credential->config),
                'client_id' => (string) $type->clientId($credential->config),
                'client_secret' => (string) $type->clientSecret($credential->config),
            ], fn (string $value, string $key) => $key !== 'client_secret' || $value !== '', ARRAY_FILTER_USE_BOTH));
        } catch (ConnectionException $e) {
            throw new RuntimeException(__('oauth.token_request_failed', ['message' => $e->getMessage()]));
        }

        $tokens = $response->json();

        if (! is_array($tokens) || ! is_string($tokens['access_token'] ?? null) || $tokens['access_token'] === '') {
            $message = is_array($tokens) ? ($tokens['error_description'] ?? $tokens['error'] ?? null) : null;

            throw new RuntimeException(__('oauth.token_request_failed', ['message' => $message ?? 'HTTP '.$response->status()]));
        }

        return $tokens;
    }

    protected function typeOf(Credential $credential): OAuthCredentialType
    {
        $type = $credential->credentialType();

        if (! $type instanceof OAuthCredentialType) {
            throw new RuntimeException(__('oauth.not_an_oauth_setting', ['name' => $credential->description]));
        }

        return $type;
    }
}
