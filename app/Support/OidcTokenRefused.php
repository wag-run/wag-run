<?php

namespace App\Support;

use App\Models\OidcProvider;
use RuntimeException;

/**
 * A sign-in provider's token endpoint refused a request, such as a refresh
 * token it no longer accepts ("invalid_grant").
 */
class OidcTokenRefused extends RuntimeException
{
    public function __construct(public readonly OidcProvider $provider, public readonly ?string $error, string $description)
    {
        parent::__construct(__('oidc.name_refused_the_token_request', ['name' => $provider->name, 'message' => $description]));
    }

    /**
     * Whether the person's sign-in itself was refused, so they must sign in
     * again: it expired, was revoked, or their account was turned off.
     */
    public function signInRefused(): bool
    {
        return in_array($this->error, ['invalid_grant', 'interaction_required', 'login_required', 'consent_required'], true);
    }
}
