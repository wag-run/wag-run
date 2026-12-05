<?php

namespace App\Enums;

use App\Models\DelegatedAccess;

/**
 * How a sign-in provider issues a token for another service as a member,
 * for delegated access ({@see DelegatedAccess}).
 */
enum DelegatedAccessMethod: string
{
    /** Redeem the member's refresh token for the service's scopes. Works with most providers, Microsoft Entra ID included. */
    case RefreshToken = 'refresh_token';

    /** Microsoft Entra ID's on-behalf-of flow: a token for wag.run itself is swapped for one to the service. */
    case OnBehalfOf = 'on_behalf_of';

    /** OAuth 2.0 Token Exchange (RFC 8693), as Okta and Keycloak offer. */
    case TokenExchange = 'token_exchange';

    /** Google: the scopes are asked for when members sign in, then the refresh token is redeemed for them. */
    case GoogleScopes = 'google_scopes';

    public function label(): string
    {
        return match ($this) {
            self::RefreshToken => __('enums.delegated_access_method.refresh_token'),
            self::OnBehalfOf => __('enums.delegated_access_method.on_behalf_of'),
            self::TokenExchange => __('enums.delegated_access_method.token_exchange'),
            self::GoogleScopes => __('enums.delegated_access_method.google_scopes'),
        };
    }

    public function help(): string
    {
        return match ($this) {
            self::RefreshToken => __('enums.delegated_access_method.refresh_token_help'),
            self::OnBehalfOf => __('enums.delegated_access_method.on_behalf_of_help'),
            self::TokenExchange => __('enums.delegated_access_method.token_exchange_help'),
            self::GoogleScopes => __('enums.delegated_access_method.google_scopes_help'),
        };
    }

    /**
     * Whether the scopes are asked for when members sign in, as Google
     * needs, rather than only when a token is issued.
     */
    public function asksAtSignIn(): bool
    {
        return $this === self::GoogleScopes;
    }

    /**
     * Whether entries with this method name an audience.
     */
    public function usesAudience(): bool
    {
        return $this === self::TokenExchange;
    }
}
