<?php

namespace App\Services;

use App\Credentials\Types\OidcExchange;
use App\Models\Credential;
use App\Models\OidcIdentity;
use App\Models\OidcProvider;
use App\Models\PersonalConnection;
use App\Models\User;
use App\Support\OidcClient;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Gets a person a token for another service from the organization's sign-in
 * provider, for a Company sign-in ({@see OidcExchange}) credential: the
 * provider swaps the person's own sign-in for a token that service accepts,
 * so the service sees, and limits, that person.
 *
 * The person's sign-in is the refresh token the provider issued when they
 * last signed in to wag.run with it, which most providers issue only when
 * asked for the offline_access scope. It is kept only while a credential
 * exchanges that provider's sign-in. Two ways to swap it:
 *
 * - TOKEN_EXCHANGE: OAuth 2.0 Token Exchange (RFC 8693). The refresh token
 *   gets a fresh access token, which is exchanged for one for the audience,
 *   resource and scopes on the credential.
 * - REFRESH_TOKEN: the refresh token is redeemed directly for an access
 *   token with the credential's scopes, as Microsoft Entra ID allows for
 *   any API the app may call for the person.
 *
 * The token is kept on the person's {@see PersonalConnection} until shortly
 * before it expires, and thrown away when the credential's settings change.
 */
class OidcTokenExchange
{
    public const TOKEN_EXCHANGE = 'token_exchange';

    public const REFRESH_TOKEN = 'refresh_token';

    /**
     * Seconds before a token expires that it counts as expired.
     */
    protected const EXPIRY_MARGIN = 60;

    /**
     * How long a token is kept when the provider does not say how long it lasts.
     */
    protected const DEFAULT_LIFETIME = 300;

    public function __construct(protected OidcClient $client) {}

    /**
     * Whether any credential exchanges this provider's sign-in, so its
     * refresh tokens are worth keeping.
     */
    public function usedWith(OidcProvider $provider): bool
    {
        return Credential::query()
            ->where('type', OidcExchange::KEY)
            ->whereIn('workspace_id', $provider->organization->workspaces()->select('id'))
            ->get()
            ->contains(fn (Credential $credential) => ($credential->config['provider'] ?? null) === $provider->id);
    }

    /**
     * Why this person can't use the credential right now, or null when
     * they can: the provider is gone or off, or they have not signed in
     * with it since it started keeping sign-ins.
     */
    public function unavailableBecause(Credential $credential, User $user): ?string
    {
        try {
            $this->identity($this->provider($credential), $user);
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * The person's connection to the credential, holding a working token
     * for the service, exchanged afresh when there is none or it is about
     * to expire.
     *
     * @throws RuntimeException with a message for people when the exchange can't be made
     */
    public function connection(Credential $credential, User $user): PersonalConnection
    {
        $provider = $this->provider($credential);
        $identity = $this->identity($provider, $user);
        $fingerprint = $this->fingerprint($credential);
        $find = fn (): PersonalConnection => PersonalConnection::query()->firstOrNew(['credential_id' => $credential->id, 'user_id' => $user->id], ['config' => []]);

        $connection = $find();

        if ($this->usable($connection, $fingerprint)) {
            return $connection;
        }

        // One exchange at a time for a person: a provider that rotates
        // refresh tokens accepts each only once.
        return Cache::lock('oidc-exchange:'.$identity->id, 30)->block(15, function () use ($credential, $provider, $identity, $fingerprint, $find) {
            $connection = $find();

            if ($this->usable($connection, $fingerprint)) {
                return $connection;
            }

            $tokens = $this->exchange($credential, $provider, $identity->refresh());
            $expiresIn = is_numeric($tokens['expires_in'] ?? null) ? (int) $tokens['expires_in'] : self::DEFAULT_LIFETIME;

            $connection->config = [
                'access_token' => $tokens['access_token'],
                'expires_at' => now()->getTimestamp() + $expiresIn,
                'for' => $fingerprint,
            ];
            $connection->save();

            return $connection;
        });
    }

    /**
     * @return array<string, mixed> the provider's token response for the service
     *
     * @throws RuntimeException
     */
    protected function exchange(Credential $credential, OidcProvider $provider, OidcIdentity $identity): array
    {
        $config = $credential->config;
        $scope = trim((string) ($config['scope'] ?? ''));
        $refreshToken = (string) $identity->refresh_token;

        if ($refreshToken === '') {
            throw new RuntimeException(__('connections.sign_in_again', ['provider' => $provider->name]));
        }

        if (($config['method'] ?? self::TOKEN_EXCHANGE) === self::REFRESH_TOKEN) {
            return $this->redeem($provider, $identity, $refreshToken, $scope);
        }

        $signIn = $this->redeem($provider, $identity, $refreshToken);

        return $this->client->tokens($provider, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:token-exchange',
            'subject_token' => $signIn['access_token'],
            'subject_token_type' => 'urn:ietf:params:oauth:token-type:access_token',
            'requested_token_type' => 'urn:ietf:params:oauth:token-type:access_token',
            'audience' => trim((string) ($config['audience'] ?? '')),
            'resource' => trim((string) ($config['resource'] ?? '')),
            'scope' => $scope,
        ]);
    }

    /**
     * Redeem the person's refresh token for an access token, keeping the
     * new refresh token when the provider rotates them.
     *
     * @return array<string, mixed>
     *
     * @throws RuntimeException
     */
    protected function redeem(OidcProvider $provider, OidcIdentity $identity, string $refreshToken, string $scope = ''): array
    {
        $tokens = $this->client->tokens($provider, [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'scope' => $scope,
        ]);

        if (is_string($tokens['refresh_token'] ?? null) && $tokens['refresh_token'] !== '' && $tokens['refresh_token'] !== $refreshToken) {
            $identity->forceFill(['refresh_token' => $tokens['refresh_token']])->save();
        }

        return $tokens;
    }

    /**
     * @throws RuntimeException when the credential's provider is gone or turned off
     */
    protected function provider(Credential $credential): OidcProvider
    {
        $provider = OidcProvider::query()
            ->where('organization_id', $credential->workspace->organization_id)
            ->whereKey((string) ($credential->config['provider'] ?? ''))
            ->where('enabled', true)
            ->first();

        return $provider ?? throw new RuntimeException(__('connections.sign_in_provider_gone', ['name' => $credential->description]));
    }

    /**
     * @throws RuntimeException when the person has no kept sign-in with the provider
     */
    protected function identity(OidcProvider $provider, User $user): OidcIdentity
    {
        $identity = OidcIdentity::query()->where('oidc_provider_id', $provider->id)->where('user_id', $user->id)->first();

        if (! $identity || blank($identity->refresh_token)) {
            throw new RuntimeException(__('connections.sign_in_again', ['provider' => $provider->name]));
        }

        return $identity;
    }

    protected function usable(PersonalConnection $connection, string $fingerprint): bool
    {
        $config = $connection->config;

        return filled($config['access_token'] ?? null)
            && ($config['for'] ?? null) === $fingerprint
            && is_int($config['expires_at'] ?? null)
            && now()->getTimestamp() < $config['expires_at'] - self::EXPIRY_MARGIN;
    }

    /**
     * What the kept token was exchanged for: it is good only while the
     * credential still asks for the same thing.
     */
    protected function fingerprint(Credential $credential): string
    {
        return md5((string) json_encode(array_map(
            fn (string $key) => $credential->config[$key] ?? null,
            ['provider', 'method', 'scope', 'audience', 'resource'],
        )));
    }
}
