<?php

namespace App\Credentials\Types;

use App\Credentials\CredentialField;
use App\Credentials\CredentialType;
use App\Credentials\HttpAuthenticator;
use App\Models\Organization;
use App\Services\OidcTokenExchange;
use Illuminate\Http\Client\PendingRequest;

/**
 * Calls another service as the person who started the run, with a token the
 * organization's sign-in provider issues for that service in exchange for
 * the person's own sign-in ({@see OidcTokenExchange}). Nobody connects
 * anything: signing in to wag.run with the provider is enough.
 *
 * It always acts as a person, so a run nobody started cannot use it. HTTP
 * calls send the exchanged token as a bearer token.
 */
class OidcExchange extends CredentialType implements HttpAuthenticator
{
    public const KEY = 'oidc_exchange';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('credentials.oidc_exchange.label');
    }

    public function description(): string
    {
        return __('credentials.oidc_exchange.description');
    }

    public function fields(): array
    {
        return [
            CredentialField::select('provider', __('credentials.oidc_exchange.provider'), $this->providers()),
            CredentialField::select('method', __('credentials.oidc_exchange.method'), [
                OidcTokenExchange::TOKEN_EXCHANGE => __('credentials.oidc_exchange.method_token_exchange'),
                OidcTokenExchange::REFRESH_TOKEN => __('credentials.oidc_exchange.method_refresh_token'),
            ], default: OidcTokenExchange::TOKEN_EXCHANGE),
            CredentialField::text('scope', __('credentials.oauth2.scopes'), required: false, help: __('credentials.oidc_exchange.scope_help')),
            CredentialField::text('audience', __('credentials.oidc_exchange.audience'), required: false, help: __('credentials.oidc_exchange.audience_help')),
            CredentialField::url('resource', __('credentials.oidc_exchange.resource'), help: __('credentials.oidc_exchange.resource_help')),
        ];
    }

    public function alwaysPerPerson(): bool
    {
        return true;
    }

    public function authenticate(PendingRequest $request, array $config): PendingRequest
    {
        return $request->withToken((string) ($config['access_token'] ?? ''));
    }

    /**
     * The sign-in providers of the organization the request is about, to
     * choose from: id => name.
     *
     * @return array<string, string>
     */
    protected function providers(): array
    {
        return Organization::current()?->oidcProviders()->where('enabled', true)->orderBy('name')->pluck('name', 'id')->all() ?? [];
    }
}
