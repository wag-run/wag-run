<?php

namespace App\Credentials\Types;

use App\Credentials\CredentialType;
use App\Credentials\HttpAuthenticator;
use App\Models\DelegatedAccess;
use App\Services\DelegatedTokens;
use Illuminate\Http\Client\PendingRequest;

/**
 * How a node's authentication setting reads when it names a delegated access
 * entry: a token the organization's sign-in provider issued for the person
 * the run acts as, sent as a bearer token. Nobody adds one under a
 * workspace's credentials: organization admins keep the entries
 * ({@see DelegatedAccess}), and a run gets the token when a step needs it
 * ({@see DelegatedTokens}).
 */
class DelegatedAccessType extends CredentialType implements HttpAuthenticator
{
    public function key(): string
    {
        return DelegatedAccess::CREDENTIAL_TYPE;
    }

    public function label(): string
    {
        return __('delegated_access.title');
    }

    public function description(): string
    {
        return __('delegated_access.credential_description');
    }

    public function fields(): array
    {
        return [];
    }

    public function creatable(): bool
    {
        return false;
    }

    public function secretValues(array $config): array
    {
        $token = $config['access_token'] ?? null;

        return is_string($token) && $token !== '' ? [$token] : [];
    }

    public function authenticate(PendingRequest $request, array $config): PendingRequest
    {
        return $request->withToken((string) ($config['access_token'] ?? ''));
    }
}
