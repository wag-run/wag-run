<?php

namespace App\Credentials\Types;

use App\Credentials\CredentialField;
use App\Credentials\CredentialType;

/**
 * An OAuth app registered at a provider: its client ID and secret. It
 * authenticates nothing by itself. Plugin OAuth connections name one, and
 * connect through it, so the app is set up once and everyone in the
 * workspace connects their own account against it.
 */
class OAuthApp extends CredentialType
{
    public const KEY = 'oauth_app';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('credentials.oauth_app.label');
    }

    public function description(): string
    {
        return __('credentials.oauth_app.description');
    }

    public function fields(): array
    {
        return [
            CredentialField::text('client_id', __('credentials.oauth2.client_id')),
            CredentialField::secret('client_secret', __('credentials.oauth2.client_secret')),
        ];
    }
}
