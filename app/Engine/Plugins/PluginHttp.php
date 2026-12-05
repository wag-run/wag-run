<?php

namespace App\Engine\Plugins;

use App\Credentials\HttpAuthenticator;
use App\Credentials\OAuthCredentialType;
use App\Models\Credential;
use App\Models\Workspace;
use App\Services\OAuthConnections;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Answers a plugin's ctx.http.request. The plugin says what to send; PHP
 * decides whether it may: the host must be one the plugin was approved to
 * reach, a credential must be one of the step's own credential inputs and
 * of a type the plugin was approved to use. PHP adds the authentication and
 * sends the request through the guarded client, which refuses internal
 * addresses, so the plugin never sees a secret.
 *
 * Redirects are not followed: a 3xx comes back to the plugin as it is.
 */
class PluginHttp
{
    public const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'];

    protected const MAX_RESPONSE_BYTES = 5 * 1024 * 1024;

    protected const MAX_TIMEOUT = 120;

    /**
     * Headers a plugin may not set: the client and PHP decide these.
     */
    protected const RESERVED_HEADERS = ['host', 'content-length', 'transfer-encoding', 'connection', 'cookie', 'proxy-authorization'];

    /**
     * @param  list<string>  $credentialIds  the credentials the step's inputs hold, the only ones it may use
     */
    public function __construct(
        protected InstalledPlugin $plugin,
        protected Workspace $workspace,
        protected array $credentialIds,
    ) {}

    /**
     * Answer one ctx call. Only http.request exists so far.
     *
     * @param  array<string, mixed>  $params
     * @return array{result?: mixed, error?: array{code: int, message: string, data: array{kind: string}}}
     */
    public function answer(string $method, array $params): array
    {
        if ($method !== 'http.request') {
            return $this->error('method_not_found', __('plugins.http.unknown_call', ['method' => $method]));
        }

        try {
            return ['result' => $this->request($params)];
        } catch (PluginHttpRefusal $e) {
            return $this->error($e->kind, $e->getMessage());
        } catch (ConnectionException $e) {
            return $this->error('connection_failed', __('plugins.http.connection_failed', ['message' => $e->getMessage()]));
        } catch (RuntimeException $e) {
            return $this->error('request_failed', $e->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{status: int, ok: bool, headers: array<string, string>, body: mixed}
     */
    protected function request(array $params): array
    {
        $method = strtoupper((string) ($params['method'] ?? 'GET'));
        $url = (string) ($params['url'] ?? '');
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (! in_array($method, self::METHODS, true)) {
            throw new PluginHttpRefusal('bad_request', __('plugins.http.bad_method', ['method' => $method]));
        }

        if (! in_array($parts['scheme'] ?? null, ['https', 'http'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new PluginHttpRefusal('bad_request', __('plugins.http.bad_url'));
        }

        if (! self::hostAllowed($this->plugin->permissions()['hosts'], $host)) {
            throw new PluginHttpRefusal('host_not_allowed', __('plugins.http.host_not_allowed', ['host' => $host]));
        }

        $headers = [];

        foreach ((array) ($params['headers'] ?? []) as $name => $value) {
            if (is_string($name) && ! in_array(strtolower($name), self::RESERVED_HEADERS, true) && (is_string($value) || is_numeric($value))) {
                $headers[$name] = (string) $value;
            }
        }

        $request = Http::guarded($this->workspace)
            ->timeout(max(1, min(self::MAX_TIMEOUT, (int) ($params['timeout'] ?? 30))))
            ->withOptions(['allow_redirects' => false])
            ->withHeaders($headers);

        $query = array_filter((array) ($params['query'] ?? []), fn ($value, $key) => is_string($key) && is_scalar($value), ARRAY_FILTER_USE_BOTH);

        if ($query !== []) {
            $request->withQueryParameters(array_map(fn ($value) => is_bool($value) ? ($value ? 'true' : 'false') : (string) $value, $query));
        }

        $credential = $params['credential'] ?? null;

        if ($credential !== null && $credential !== '') {
            $request = $this->authenticate($request, $this->credential($credential));
        }

        $options = [];
        $body = $params['body'] ?? null;

        if ($body !== null) {
            $options = is_string($body)
                ? ['body' => $body]
                : ['json' => $body];

            if (is_string($body) && ! array_key_exists('content-type', array_change_key_case($headers))) {
                $request->withHeaders(['Content-Type' => 'text/plain']);
            }
        }

        return $this->response($request->send($method, $url, $options));
    }

    protected function credential(mixed $id): Credential
    {
        if (! is_string($id) || ! Str::isUuid($id) || ! in_array($id, $this->credentialIds, true)) {
            throw new PluginHttpRefusal('credential_not_allowed', __('plugins.http.credential_not_an_input'));
        }

        $credential = $this->workspace->credentials()->whereKey($id)->first();

        if (! $credential) {
            throw new PluginHttpRefusal('credential_not_allowed', __('plugins.http.credential_missing'));
        }

        $allowed = array_map($this->plugin->manifest->credentialTypeKey(...), $this->plugin->permissions()['credential_types']);

        if (! in_array($credential->type, $allowed, true)) {
            throw new PluginHttpRefusal('credential_not_allowed', __('plugins.http.credential_type_not_allowed', ['name' => $credential->description]));
        }

        return $credential;
    }

    protected function authenticate(PendingRequest $request, Credential $credential): PendingRequest
    {
        $type = $credential->credentialType();

        if (! $type instanceof HttpAuthenticator) {
            throw new PluginHttpRefusal('credential_not_allowed', __('plugins.http.credential_type_not_allowed', ['name' => $credential->description]));
        }

        $config = $type instanceof OAuthCredentialType
            ? [...$credential->config, 'access_token' => app(OAuthConnections::class)->accessToken($credential)]
            : $credential->config;

        return $type->authenticate($request, $config);
    }

    /**
     * @return array{status: int, ok: bool, headers: array<string, string>, body: mixed}
     */
    protected function response(Response $response): array
    {
        $raw = $response->body();

        if (strlen($raw) > self::MAX_RESPONSE_BYTES) {
            throw new PluginHttpRefusal('response_too_large', __('plugins.http.response_too_large'));
        }

        $type = strtolower((string) $response->header('Content-Type'));
        $body = str_contains($type, 'json') ? json_decode($raw, true, 512, JSON_BIGINT_AS_STRING) : null;

        if ($body === null) {
            $body = mb_check_encoding($raw, 'UTF-8') ? $raw : null;
        }

        return [
            'status' => $response->status(),
            'ok' => $response->successful(),
            'headers' => array_change_key_case(array_map(fn (array $values) => implode(', ', $values), $response->headers())),
            'body' => $body,
        ];
    }

    /**
     * Whether $host matches one of the patterns: an exact name, or
     * "*.example.com" for any subdomain of example.com.
     *
     * @param  list<string>  $patterns
     */
    public static function hostAllowed(array $patterns, string $host): bool
    {
        $host = strtolower(rtrim($host, '.'));

        foreach ($patterns as $pattern) {
            $pattern = strtolower($pattern);

            if (str_starts_with($pattern, '*.') ? str_ends_with($host, substr($pattern, 1)) : $host === $pattern) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{error: array{code: int, message: string, data: array{kind: string}}}
     */
    protected function error(string $kind, string $message): array
    {
        return ['error' => ['code' => 2000, 'message' => $message, 'data' => ['kind' => $kind]]];
    }
}
