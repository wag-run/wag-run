<?php

namespace App\Support;

use App\Models\OidcProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The OpenID Connect authorization code flow with PKCE, against a provider
 * found through its discovery document.
 *
 * The ID token comes straight from the provider's token endpoint over TLS,
 * so, as OpenID Connect Core 3.1.3.7 allows, its issuer is trusted from the
 * TLS connection instead of a signature check. Its issuer, audience, expiry
 * and nonce are still checked. This is why the issuer must use https (plain
 * http is accepted only for localhost on a self-hosted install, for local
 * development).
 *
 * On the hosted version, organization admins choose the issuer, and its
 * discovery document names the other endpoints, so every request the server
 * makes is checked against internal addresses first ({@see NetworkGuard}).
 */
class OidcClient
{
    protected const CLOCK_SKEW_SECONDS = 120;

    /**
     * The provider's discovery document, cached for an hour.
     *
     * @return array<string, mixed>
     *
     * @throws RuntimeException when the provider cannot be reached or its document is not valid
     */
    public function discover(OidcProvider $provider): array
    {
        static::assertSecureIssuer($provider->normalizedIssuer());

        return Cache::remember('oidc:discovery:'.sha1($provider->normalizedIssuer()), now()->addHour(), function () use ($provider) {
            $url = $provider->normalizedIssuer().'/.well-known/openid-configuration';

            try {
                $response = $this->request($url)->get($url);
            } catch (ConnectionException) {
                throw new RuntimeException(__('oidc.could_not_reach_name', ['name' => $provider->name]));
            } catch (RuntimeException) {
                throw static::notOnTheInternet($url);
            }

            $document = $response->successful() ? $response->json() : null;

            if (! is_array($document) || ! isset($document['authorization_endpoint'], $document['token_endpoint'], $document['issuer'])) {
                throw new RuntimeException(__('oidc.name_did_not_return_a', ['name' => $provider->name]));
            }

            if (rtrim((string) $document['issuer'], '/') !== $provider->normalizedIssuer()) {
                throw new RuntimeException(__('oidc.issuer_in_name_s_discovery', ['name' => $provider->name]));
            }

            return $document;
        });
    }

    /**
     * Where to send the user to sign in, plus the values to keep in the
     * session until they come back. The email they typed on the sign-in page,
     * if any, goes along as a login hint so the provider can fill it in.
     *
     * @return array{url: string, state: string, nonce: string, verifier: string}
     */
    public function authorizationRequest(OidcProvider $provider, string $redirectUri, ?string $loginHint = null): array
    {
        $document = $this->discover($provider);
        $state = Str::random(40);
        $nonce = Str::random(40);
        $verifier = Str::random(64);

        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $provider->client_id,
            'redirect_uri' => $redirectUri,
            'scope' => $this->scopes($provider),
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => static::base64UrlEncode(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
            'login_hint' => $loginHint,
            ...$this->offlineParameters($provider),
        ], arg_separator: '&', encoding_type: PHP_QUERY_RFC3986);

        $endpoint = (string) $document['authorization_endpoint'];

        return [
            'url' => $endpoint.(str_contains($endpoint, '?') ? '&' : '?').$query,
            'state' => $state,
            'nonce' => $nonce,
            'verifier' => $verifier,
        ];
    }

    /**
     * Exchange the authorization code for tokens and return the checked
     * claims about the user, completed from the userinfo endpoint when the
     * ID token leaves out their email or name.
     *
     * @return array<string, mixed>
     *
     * @throws RuntimeException when the exchange fails or the ID token is not valid
     */
    public function claims(OidcProvider $provider, string $code, string $redirectUri, string $verifier, string $nonce): array
    {
        return $this->signIn($provider, $code, $redirectUri, $verifier, $nonce)['claims'];
    }

    /**
     * What claims() returns, plus the refresh token the provider issued
     * with the sign-in, if it issued one: most do only when asked for
     * offline access, which a provider with delegated access asks for.
     *
     * @return array{claims: array<string, mixed>, refresh_token: string|null}
     *
     * @throws RuntimeException when the exchange fails or the ID token is not valid
     */
    public function signIn(OidcProvider $provider, string $code, string $redirectUri, string $verifier, string $nonce): array
    {
        $document = $this->discover($provider);

        $tokenEndpoint = (string) $document['token_endpoint'];

        try {
            $response = $this->request($tokenEndpoint)->withoutRedirecting()->asForm()
                ->withBasicAuth(rawurlencode($provider->client_id), rawurlencode($provider->client_secret))
                ->post($tokenEndpoint, [
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                    'redirect_uri' => $redirectUri,
                    'code_verifier' => $verifier,
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException(__('oidc.could_not_reach_name', ['name' => $provider->name]));
        } catch (RuntimeException) {
            throw static::notOnTheInternet($tokenEndpoint);
        }

        $tokens = $response->json();

        if (! $response->successful() || ! is_array($tokens) || ! is_string($tokens['id_token'] ?? null)) {
            throw new RuntimeException(__('oidc.name_did_not_accept_the', ['name' => $provider->name]));
        }

        $claims = $this->validatedIdToken($provider, $tokens['id_token'], $nonce);

        return [
            'claims' => $this->completedFromUserInfo($claims, $document, $tokens),
            'refresh_token' => is_string($tokens['refresh_token'] ?? null) && $tokens['refresh_token'] !== '' ? $tokens['refresh_token'] : null,
        ];
    }

    /**
     * Ask the provider's token endpoint, as the provider's client, for
     * tokens with a grant other than the sign-in's own, such as a refresh
     * token or a token exchange.
     *
     * @param  array<string, string|null>  $parameters  the grant's parameters; empty ones are left out
     * @return array<string, mixed> the token response, which has an access_token
     *
     * @throws OidcTokenRefused when the provider refuses
     * @throws RuntimeException when the provider cannot be reached
     */
    public function tokens(OidcProvider $provider, array $parameters): array
    {
        $tokenEndpoint = (string) $this->discover($provider)['token_endpoint'];

        try {
            $response = $this->request($tokenEndpoint)->withoutRedirecting()->asForm()
                ->withBasicAuth(rawurlencode($provider->client_id), rawurlencode($provider->client_secret))
                ->post($tokenEndpoint, array_filter($parameters, fn (?string $value) => $value !== null && $value !== ''));
        } catch (ConnectionException) {
            throw new RuntimeException(__('oidc.could_not_reach_name', ['name' => $provider->name]));
        } catch (RuntimeException) {
            throw static::notOnTheInternet($tokenEndpoint);
        }

        $tokens = $response->json();

        if (! $response->successful() || ! is_array($tokens) || ! is_string($tokens['access_token'] ?? null) || $tokens['access_token'] === '') {
            $error = is_array($tokens) && is_string($tokens['error'] ?? null) ? $tokens['error'] : null;
            $description = is_array($tokens) && is_string($tokens['error_description'] ?? null) ? $tokens['error_description'] : null;

            throw new OidcTokenRefused($provider, $error, $description ?? $error ?? 'HTTP '.$response->status());
        }

        return $tokens;
    }

    /**
     * The ID token's claims, with the email and name filled in from the
     * userinfo endpoint when the token leaves either out. Where both give a
     * value, the ID token's wins, since its claims were checked.
     *
     * @param  array<string, mixed>  $claims  from the checked ID token
     * @param  array<string, mixed>  $document  the discovery document
     * @param  array<string, mixed>  $tokens  the token endpoint's response
     * @return array<string, mixed>
     */
    protected function completedFromUserInfo(array $claims, array $document, array $tokens): array
    {
        $lacksProfile = ! isset($claims['email']) || ! isset($claims['name']);
        $endpoint = $document['userinfo_endpoint'] ?? null;
        $accessToken = $tokens['access_token'] ?? null;

        if (! $lacksProfile || ! is_string($endpoint) || ! is_string($accessToken)) {
            return $claims;
        }

        $userInfo = $this->userInfo($endpoint, $accessToken, (string) $claims['sub']);
        $idTokenValues = array_filter($claims, fn (mixed $value) => $value !== null);

        return [...$userInfo, ...$idTokenValues];
    }

    /**
     * @return array<string, mixed>
     */
    protected function validatedIdToken(OidcProvider $provider, string $idToken, string $nonce): array
    {
        $parts = explode('.', $idToken);
        $claims = count($parts) === 3 ? json_decode(static::base64UrlDecode($parts[1]), true) : null;

        if (! is_array($claims) || ! is_string($claims['sub'] ?? null) || $claims['sub'] === '') {
            throw new RuntimeException(__('oidc.id_token_from_name_could', ['name' => $provider->name]));
        }

        $audiences = (array) ($claims['aud'] ?? []);
        $now = time();

        $problem = match (true) {
            rtrim((string) ($claims['iss'] ?? ''), '/') !== $provider->normalizedIssuer() => 'issuer',
            ! in_array($provider->client_id, $audiences, true) => 'audience',
            count($audiences) > 1 && ($claims['azp'] ?? null) !== $provider->client_id => 'authorized party',
            ! is_numeric($claims['exp'] ?? null) || (int) $claims['exp'] < $now - self::CLOCK_SKEW_SECONDS => 'expiry',
            is_numeric($claims['iat'] ?? null) && (int) $claims['iat'] > $now + self::CLOCK_SKEW_SECONDS => 'issue time',
            ! hash_equals($nonce, (string) ($claims['nonce'] ?? '')) => 'nonce',
            default => null,
        };

        if ($problem) {
            throw new RuntimeException(__('oidc.id_token_from_name_failed', ['name' => $provider->name, 'check' => $problem]));
        }

        return $claims;
    }

    /**
     * @return array<string, mixed>
     */
    protected function userInfo(string $endpoint, string $accessToken, string $subject): array
    {
        try {
            $info = $this->request($endpoint)->withToken($accessToken)->get($endpoint)->json();
        } catch (ConnectionException|RuntimeException) {
            return [];
        }

        return is_array($info) && ($info['sub'] ?? null) === $subject ? $info : [];
    }

    /**
     * A request to one of the provider's endpoints. On the hosted version
     * neither the URL nor any redirect from it may reach an internal address,
     * and each connection is pinned to the address that was checked, so DNS
     * can't send it somewhere else. A self-hosted install often runs its
     * provider on its own network, so it isn't checked.
     *
     * Sending a checked request throws a RuntimeException when the URL
     * doesn't reach a public address.
     */
    protected function request(string $url): PendingRequest
    {
        $request = Http::timeout(10)->acceptJson();

        return config('app.self_hosted') ? $request : $request->guarded();
    }

    protected static function notOnTheInternet(string $url): RuntimeException
    {
        return new RuntimeException(__('oidc.host_is_not_on_the_internet', ['host' => (string) parse_url($url, PHP_URL_HOST)]));
    }

    /**
     * The scopes a sign-in asks for: the provider's own, plus, while it has
     * delegated access, offline access (so it issues a refresh token) and the
     * scopes of entries that must be asked for at sign-in, as Google's must.
     */
    protected function scopes(OidcProvider $provider): string
    {
        $scopes = preg_split('/[\s,]+/', $provider->scopes, flags: PREG_SPLIT_NO_EMPTY) ?: [];
        $delegated = $provider->delegatedAccesses()->get();

        if ($delegated->isNotEmpty() && ! $provider->isGoogle()) {
            $scopes[] = 'offline_access';
        }

        foreach ($delegated as $entry) {
            if ($entry->method->asksAtSignIn()) {
                array_push($scopes, ...$entry->scopeList());
            }
        }

        return implode(' ', array_unique(['openid', ...$scopes]));
    }

    /**
     * Google asks for offline access with parameters instead of a scope, and
     * issues a refresh token only when the person is asked to agree.
     *
     * @return array<string, string>
     */
    protected function offlineParameters(OidcProvider $provider): array
    {
        return $provider->isGoogle() && $provider->delegatesAccess()
            ? ['access_type' => 'offline', 'prompt' => 'consent', 'include_granted_scopes' => 'true']
            : [];
    }

    /**
     * @throws RuntimeException when the issuer is not https (or, on a self-hosted install, http on localhost)
     */
    public static function assertSecureIssuer(string $issuer): void
    {
        $scheme = parse_url($issuer, PHP_URL_SCHEME);
        $host = parse_url($issuer, PHP_URL_HOST);

        if ($scheme === 'https' || ($scheme === 'http' && config('app.self_hosted') && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true))) {
            return;
        }

        throw new RuntimeException(__('oidc.issuer_must_be_an_https'));
    }

    public static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $value): string
    {
        $value = strtr($value, '-_', '+/');

        return (string) base64_decode(str_pad($value, (int) (ceil(strlen($value) / 4) * 4), '='), true);
    }
}
