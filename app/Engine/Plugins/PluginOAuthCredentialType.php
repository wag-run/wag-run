<?php

namespace App\Engine\Plugins;

use App\Credentials\CredentialField;
use App\Credentials\OAuthCredentialType;
use App\Credentials\Types\OAuthApp;
use App\Models\Credential;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * An OAuth 2.0 credential type a plugin declares with defineOAuthCredential:
 * the provider's URLs, scopes, and consent parameters come from the
 * manifest; the client ID and secret from an {@see OAuthApp} setting the
 * connection names, so the app is set up once per workspace and each person
 * connects their own account through it. PHP runs the flow, keeps the tokens
 * and refreshes them, and authenticates the plugin's requests: the plugin
 * never sees a token.
 *
 * The URLs may use the connection's own fields as {{name}} placeholders, so
 * they pass the network guard like an HTTP call's, and their hosts must be
 * among those the plugin was approved to reach: the token request carries
 * the OAuth app's client secret.
 */
class PluginOAuthCredentialType extends OAuthCredentialType
{
    use AppliesManifestAuthentication;

    /**
     * @param  array<string, mixed>  $definition  one of the manifest's credentials, of kind oauth2
     */
    public function __construct(public readonly PluginManifest $manifest, public readonly array $definition) {}

    public function key(): string
    {
        return $this->manifest->type($this->definition['key']);
    }

    public function provider(): string
    {
        return $this->key();
    }

    public function label(): string
    {
        return $this->definition['label'];
    }

    public function description(): string
    {
        return (string) ($this->definition['description'] ?? '');
    }

    public function fields(): array
    {
        return [
            CredentialField::credential('app', __('credentials.plugin_oauth.app'), [OAuthApp::KEY], help: __('credentials.plugin_oauth.app_help', ['provider' => $this->label()])),
            ...PluginCredentialType::manifestFields($this->definition),
        ];
    }

    /**
     * @throws RuntimeException when its host isn't one the plugin may reach
     */
    public function authorizeUrl(array $config): string
    {
        return $this->approved($this->fill((string) $this->definition['authorize_url'], $config));
    }

    /**
     * @throws RuntimeException when its host isn't one the plugin may reach
     */
    public function tokenUrl(array $config): string
    {
        return $this->approved($this->fill((string) $this->definition['token_url'], $config));
    }

    /**
     * $url, when it's https on a host the plugin was approved to reach.
     *
     * @throws RuntimeException when it isn't
     */
    protected function approved(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || ! PluginHttp::hostAllowed($this->manifest->permissions()['hosts'], $host)) {
            throw new RuntimeException(__('plugins.http.host_not_allowed', ['host' => $host]));
        }

        return $url;
    }

    public function clientId(array $config): ?string
    {
        return $this->app($config)?->config['client_id'] ?? null;
    }

    public function clientSecret(array $config): ?string
    {
        return $this->app($config)?->config['client_secret'] ?? null;
    }

    public function scopes(array $config): array
    {
        return array_values(array_map('strval', (array) ($this->definition['scopes'] ?? [])));
    }

    public function authorizeParameters(): array
    {
        return array_map('strval', (array) ($this->definition['authorize_parameters'] ?? []));
    }

    public function accountName(string $accessToken): ?string
    {
        return null;
    }

    public function hasUserUrls(): bool
    {
        return true;
    }

    /**
     * A connection names its OAuth app first, so it's added on the
     * Credentials page, never straight from a node.
     */
    public function connectsFromNodes(): bool
    {
        return false;
    }

    /**
     * Refuse to connect through an app outside the connection's workspace.
     */
    public function prepareConnection(Credential $credential): void
    {
        $app = $this->app($credential->config);

        if ($app === null || $app->workspace_id !== $credential->workspace_id) {
            throw new RuntimeException(__('credentials.plugin_oauth.app_missing'));
        }
    }

    public function authenticate(PendingRequest $request, array $config): PendingRequest
    {
        return $this->applyAuthentication($request, (array) ($this->definition['authenticate'] ?? ['type' => 'header', 'name' => 'Authorization', 'value' => 'Bearer {{access_token}}']), $config);
    }

    /**
     * The OAuth app setting the connection names.
     *
     * @param  array<string, mixed>  $config
     */
    protected function app(array $config): ?Credential
    {
        $id = $config['app'] ?? null;

        return is_string($id) && Str::isUuid($id)
            ? Credential::query()->whereKey($id)->where('type', OAuthApp::KEY)->first()
            : null;
    }
}
