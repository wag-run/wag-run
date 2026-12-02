<?php

namespace App\Credentials\Types;

use App\Credentials\CredentialField;
use App\Credentials\OAuthCredentialType;
use App\Models\Credential;
use App\Support\McpOAuth\GuardedDiscovery;
use App\Support\McpOAuth\GuardedRegistration;
use Laravel\Mcp\Client\OAuth\AuthServerMetadata;
use Laravel\Mcp\Client\OAuth\Enums\TokenEndpointAuthMethod;
use RuntimeException;
use Throwable;

/**
 * Signs in to an MCP server the way the MCP specification describes: from
 * the server's URL alone, wag.run finds its authorization server, registers
 * itself there as a client unless the setting names one, and connects with
 * PKCE and the server as the token's resource. MCP tool call nodes send its
 * access token as a bearer token, only to this server.
 *
 * What it finds is kept on the setting: the endpoints, the resource and
 * suggested scopes, and the registered client with the server URL and
 * callback it was registered for, so it registers again only when either
 * changes.
 */
class McpOAuth extends OAuthCredentialType
{
    /**
     * Config keys the setting finds and keeps, besides the connection.
     */
    public const DISCOVERED_KEYS = ['authorization_endpoint', 'token_endpoint', 'resource', 'discovered_scope', 'registered_client_id', 'registered_client_secret', 'registered_for'];

    public function key(): string
    {
        return 'mcp_oauth';
    }

    public function provider(): string
    {
        return 'mcp';
    }

    public function label(): string
    {
        return __('credentials.mcp_oauth.label');
    }

    public function description(): string
    {
        return __('credentials.mcp_oauth.description');
    }

    public function fields(): array
    {
        return [
            CredentialField::url('server_url', __('credentials.mcp_oauth.server_url'), required: true, help: __('credentials.mcp_oauth.server_url_help')),
            CredentialField::text('scope', __('credentials.oauth2.scopes'), required: false, help: __('credentials.mcp_oauth.scopes_help')),
            CredentialField::text('client_id', __('credentials.oauth2.client_id'), required: false, help: __('credentials.mcp_oauth.client_id_help')),
            CredentialField::secret('client_secret', __('credentials.oauth2.client_secret'), required: false),
        ];
    }

    /**
     * The MCP server this setting signs in to.
     *
     * @param  array<string, mixed>  $config
     */
    public static function serverUrl(array $config): string
    {
        return trim((string) ($config['server_url'] ?? ''));
    }

    public function authorizeUrl(array $config): string
    {
        return (string) ($config['authorization_endpoint'] ?? '');
    }

    public function tokenUrl(array $config): string
    {
        return (string) ($config['token_endpoint'] ?? '');
    }

    public function clientId(array $config): ?string
    {
        return filled($config['client_id'] ?? null) ? $config['client_id'] : ($config['registered_client_id'] ?? null);
    }

    public function clientSecret(array $config): ?string
    {
        return filled($config['client_id'] ?? null) ? ($config['client_secret'] ?? null) : ($config['registered_client_secret'] ?? null);
    }

    public function scopes(array $config): array
    {
        $scope = filled($config['scope'] ?? null) ? $config['scope'] : ($config['discovered_scope'] ?? '');

        return array_values(array_filter(preg_split('/\s+/', (string) $scope) ?: []));
    }

    public function requestParameters(array $config): array
    {
        $resource = (string) ($config['resource'] ?? static::serverUrl($config));

        return $resource === '' ? [] : ['resource' => $resource];
    }

    public function hasUserUrls(): bool
    {
        return true;
    }

    public function isConfigured(array $config = []): bool
    {
        return static::serverUrl($config) !== '';
    }

    public function accountName(string $accessToken): ?string
    {
        return null;
    }

    public function secretValues(array $config): array
    {
        return [
            ...parent::secretValues($config),
            ...(is_string($config['registered_client_secret'] ?? null) && $config['registered_client_secret'] !== '' ? [$config['registered_client_secret']] : []),
        ];
    }

    public function keptOnSave(array $config): array
    {
        return [...parent::keptOnSave($config), ...array_intersect_key($config, array_flip(self::DISCOVERED_KEYS))];
    }

    /**
     * Find the server's authorization server, and register with it unless
     * the setting names a client or is already registered for this server
     * and callback.
     */
    public function prepareConnection(Credential $credential): void
    {
        $url = static::serverUrl($credential->config);
        $discovery = new GuardedDiscovery($credential->workspace);

        try {
            $found = $discovery->discover($url);
        } catch (Throwable $e) {
            throw new RuntimeException(__('credentials.mcp_oauth.could_not_find_sign_in', ['message' => $e->getMessage()]), previous: $e);
        }

        $server = $found->server;

        if ($server->codeChallengeMethodsSupported !== [] && ! in_array('S256', $server->codeChallengeMethodsSupported, true)) {
            throw new RuntimeException(__('credentials.mcp_oauth.no_pkce'));
        }

        $config = [
            ...$credential->config,
            'authorization_endpoint' => $server->authorizationEndpoint,
            'token_endpoint' => $server->tokenEndpoint,
            'resource' => $found->resource ?? $url,
            'discovered_scope' => implode(' ', $found->scopesSupported !== [] ? $found->scopesSupported : $server->scopesSupported),
        ];

        $registeredFor = $url.' '.$this->callbackUrl();

        if (blank($config['client_id'] ?? null) && ($config['registered_for'] ?? null) !== $registeredFor) {
            $config = [...$config, ...$this->register($discovery, $server, $config), 'registered_for' => $registeredFor];
        }

        $credential->config = $config;
        $credential->save();
    }

    /**
     * Register wag.run as a client of the authorization server.
     *
     * @param  array<string, mixed>  $config
     * @return array{registered_client_id: string, registered_client_secret: ?string}
     */
    protected function register(GuardedDiscovery $discovery, AuthServerMetadata $server, array $config): array
    {
        if ($server->registrationEndpoint === null) {
            throw new RuntimeException(__('credentials.mcp_oauth.no_registration'));
        }

        $supported = $server->tokenEndpointAuthMethodsSupported;
        $method = $supported === [] || in_array(TokenEndpointAuthMethod::ClientSecretPost->value, $supported, true) || ! in_array(TokenEndpointAuthMethod::None->value, $supported, true)
            ? TokenEndpointAuthMethod::ClientSecretPost
            : TokenEndpointAuthMethod::None;

        try {
            $registration = (new GuardedRegistration($discovery))->register(
                $server->registrationEndpoint,
                $this->callbackUrl(),
                implode(' ', $this->scopes($config)) ?: null,
                clientName: (string) config('app.name'),
                tokenEndpointAuthMethod: $method,
            );
        } catch (Throwable $e) {
            throw new RuntimeException(__('credentials.mcp_oauth.could_not_register', ['app' => config('app.name'), 'message' => $e->getMessage()]), previous: $e);
        }

        return ['registered_client_id' => $registration->clientId, 'registered_client_secret' => $registration->clientSecret];
    }
}
