<?php

namespace App\Services;

use App\Enums\DelegatedAccessMethod;
use App\Models\Credential;
use App\Models\DelegatedAccess;
use App\Models\DelegatedAccessToken;
use App\Models\Execution;
use App\Models\OidcIdentity;
use App\Models\OidcProvider;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Audit;
use App\Support\OidcClient;
use App\Support\OidcTokenRefused;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Gets a person a token for a delegated access entry's service from the
 * organization's sign-in provider, so the service sees, and limits, that
 * person rather than a shared account.
 *
 * The person's sign-in is the refresh token the provider issued when they
 * last signed in to wag.run with it, kept only while the provider has
 * delegated access. From it, by the entry's method:
 *
 * - Refresh token, and Google scopes: the refresh token is redeemed for an
 *   access token with the entry's scopes.
 * - On-behalf-of (Microsoft Entra ID): the refresh token gets a token for
 *   wag.run's own app, which is swapped for one to the service.
 * - Token exchange (RFC 8693): the refresh token gets a fresh access token,
 *   which is exchanged for one for the entry's audience and resource.
 *
 * A token is kept until shortly before it expires, and only for the
 * settings it was issued for. Nothing falls back to another account: a run
 * nobody started, a person who has left the workspace, and a sign-in the
 * provider no longer accepts each fail the step with what to do.
 */
class DelegatedTokens
{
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
     * The setting a step's node uses for the entry its authentication setting
     * names: the entry's service, with a token for the person the run acts as.
     * The copy is never saved. The run's first use of each entry is written
     * to the audit log.
     *
     * @throws RuntimeException with a message for people when the run can't act as anyone with it
     */
    public function credentialFor(string $entryId, Execution $execution): Credential
    {
        $workspace = $execution->workspace;

        $entry = DelegatedAccess::query()->with('provider.organization')->whereKey($entryId)->first();

        if (! $entry || $entry->provider->organization_id !== $workspace->organization_id || ! $entry->availableIn($workspace)) {
            throw new RuntimeException(__('delegated_access.errors.entry_gone'));
        }

        if (! $entry->provider->enabled) {
            throw new RuntimeException(__('delegated_access.errors.provider_off', ['provider' => $entry->provider->name]));
        }

        $person = $execution->acts_as === null ? null : User::query()->find($execution->acts_as);

        if ($person === null) {
            throw new RuntimeException(__('delegated_access.errors.run_has_no_person', ['name' => $entry->label()]));
        }

        if (! $person->isActiveIn($workspace->organization_id) || $person->roleIn($workspace) === null) {
            throw new RuntimeException(__('delegated_access.errors.person_left', ['person' => $person->name]));
        }

        $token = $this->token($entry, $person);

        if (Cache::add('delegated-access-used:'.$execution->id.':'.$entry->id, true, now()->addDay())) {
            Audit::record('delegated_access.used', $entry, $workspace, metadata: [
                'run' => $execution->id,
                'workflow' => $execution->workflow->name,
                'person' => $person->email,
            ], label: $entry->name, actor: $person);
        }

        return $this->asCredential($entry, $token, $workspace);
    }

    /**
     * The setting for an entry with a token for whoever is editing the
     * workflow, such as for listing an MCP server's tools in the editor.
     *
     * @throws RuntimeException with a message for people when the provider won't issue one
     */
    public function credentialForEditor(string $reference, Workspace $workspace, User $editor): ?Credential
    {
        $entry = DelegatedAccess::availableTo($workspace)->firstWhere('id', DelegatedAccess::idFromReference($reference));

        return $entry === null ? null : $this->asCredential($entry, $this->token($entry, $editor), $workspace);
    }

    /**
     * An unsaved setting carrying the token, as nodes read authentication.
     */
    protected function asCredential(DelegatedAccess $entry, DelegatedAccessToken $token, Workspace $workspace): Credential
    {
        $credential = new Credential([
            'type' => DelegatedAccess::CREDENTIAL_TYPE,
            'description' => $entry->label(),
            'config' => ['access_token' => $token->access_token, 'scope' => $token->scope, 'addresses' => $entry->addressList()],
        ]);
        $credential->workspace_id = $workspace->id;
        $credential->setRelation('workspace', $workspace);

        return $credential;
    }

    /**
     * The person's working token for the entry, issued afresh when there is
     * none, it is about to expire, or the entry's settings changed.
     *
     * @throws RuntimeException with a message for people when the provider won't issue one
     */
    public function token(DelegatedAccess $entry, User $person): DelegatedAccessToken
    {
        $fingerprint = $this->fingerprint($entry);
        $find = fn (): ?DelegatedAccessToken => DelegatedAccessToken::query()->where('delegated_access_id', $entry->id)->where('user_id', $person->id)->first();

        $kept = $find();

        if ($this->usable($kept, $fingerprint)) {
            return $kept;
        }

        $identity = $this->identity($entry->provider, $person);

        // One exchange at a time for a person: a provider that rotates
        // refresh tokens accepts each only once.
        return Cache::lock('delegated-access:'.$identity->id, 30)->block(15, function () use ($entry, $person, $identity, $fingerprint, $find) {
            $kept = $find();

            if ($this->usable($kept, $fingerprint)) {
                return $kept;
            }

            $tokens = $this->issue($entry, $identity->refresh(), $person);
            $expiresIn = is_numeric($tokens['expires_in'] ?? null) ? (int) $tokens['expires_in'] : self::DEFAULT_LIFETIME;

            return DelegatedAccessToken::query()->updateOrCreate(
                ['delegated_access_id' => $entry->id, 'user_id' => $person->id],
                [
                    'access_token' => $tokens['access_token'],
                    'scope' => is_string($tokens['scope'] ?? null) ? $tokens['scope'] : null,
                    'fingerprint' => $fingerprint,
                    'expires_at' => now()->addSeconds($expiresIn),
                ],
            );
        });
    }

    /**
     * Get a token for an entry, saved or not, as the person, without keeping
     * it: for an admin to check an entry's settings before editors use it.
     *
     * @return array{expires_in: int, scope: string|null}
     *
     * @throws RuntimeException with a message for people when the provider won't issue one
     */
    public function tryAs(DelegatedAccess $entry, User $person): array
    {
        $tokens = $this->issue($entry, $this->identity($entry->provider, $person), $person);

        return [
            'expires_in' => is_numeric($tokens['expires_in'] ?? null) ? (int) $tokens['expires_in'] : self::DEFAULT_LIFETIME,
            'scope' => is_string($tokens['scope'] ?? null) ? $tokens['scope'] : null,
        ];
    }

    /**
     * Throw away what was kept for the provider's delegated access: its
     * members' refresh tokens and issued tokens. For when its last entry is
     * removed.
     */
    public function forget(OidcProvider $provider): void
    {
        OidcIdentity::query()->where('oidc_provider_id', $provider->id)->whereNotNull('refresh_token')->update(['refresh_token' => null]);
        DelegatedAccessToken::query()->whereIn('delegated_access_id', $provider->delegatedAccesses()->select('id'))->delete();
    }

    /**
     * @return array<string, mixed> the provider's token response for the service
     *
     * @throws RuntimeException
     */
    protected function issue(DelegatedAccess $entry, OidcIdentity $identity, User $person): array
    {
        $provider = $entry->provider;
        $scope = implode(' ', $entry->scopeList());

        try {
            return match ($entry->method) {
                DelegatedAccessMethod::RefreshToken, DelegatedAccessMethod::GoogleScopes => $this->redeem($provider, $identity, $scope),
                DelegatedAccessMethod::OnBehalfOf => $this->client->tokens($provider, [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => (string) $this->redeem($provider, $identity, $provider->client_id.'/.default')['access_token'],
                    'requested_token_use' => 'on_behalf_of',
                    'scope' => $scope,
                ]),
                DelegatedAccessMethod::TokenExchange => $this->client->tokens($provider, [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:token-exchange',
                    'subject_token' => (string) $this->redeem($provider, $identity)['access_token'],
                    'subject_token_type' => 'urn:ietf:params:oauth:token-type:access_token',
                    'requested_token_type' => 'urn:ietf:params:oauth:token-type:access_token',
                    'audience' => trim((string) $entry->audience),
                    'resource' => trim((string) $entry->resource),
                    'scope' => $scope,
                ]),
            };
        } catch (OidcTokenRefused $refused) {
            if (! $refused->signInRefused()) {
                throw $refused;
            }

            // The provider won't take this sign-in again, so it isn't kept.
            $identity->forceFill(['refresh_token' => null])->save();

            throw new RuntimeException(__('delegated_access.errors.sign_in_refused', [
                'person' => $person->name,
                'provider' => $provider->name,
                'message' => $refused->getMessage(),
            ]), previous: $refused);
        }
    }

    /**
     * Redeem the person's refresh token for an access token, keeping the
     * new refresh token when the provider rotates them.
     *
     * @return array<string, mixed>
     *
     * @throws RuntimeException
     */
    protected function redeem(OidcProvider $provider, OidcIdentity $identity, string $scope = ''): array
    {
        $refreshToken = (string) $identity->refresh_token;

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
     * @throws RuntimeException when the person has no kept sign-in with the provider
     */
    protected function identity(OidcProvider $provider, User $person): OidcIdentity
    {
        $identity = OidcIdentity::query()->where('oidc_provider_id', $provider->id)->where('user_id', $person->id)->first();

        if (! $identity || blank($identity->refresh_token)) {
            throw new RuntimeException(__('delegated_access.errors.sign_in_again', ['person' => $person->name, 'provider' => $provider->name]));
        }

        return $identity;
    }

    protected function usable(?DelegatedAccessToken $token, string $fingerprint): bool
    {
        return $token !== null
            && $token->fingerprint === $fingerprint
            && now()->addSeconds(self::EXPIRY_MARGIN)->lt($token->expires_at);
    }

    /**
     * What a kept token was issued for: it is good only while the entry
     * still asks for the same thing.
     */
    protected function fingerprint(DelegatedAccess $entry): string
    {
        return md5((string) json_encode([$entry->oidc_provider_id, $entry->method->value, $entry->scopeList(), $entry->audience, $entry->resource]));
    }
}
