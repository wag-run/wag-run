<?php

namespace Tests\Fixtures\Packages\Acme;

use App\Credentials\CredentialField;
use App\Credentials\CredentialType;

class AcmeAccount extends CredentialType
{
    public function key(): string
    {
        return 'acme_account';
    }

    public function label(): string
    {
        return 'Acme account';
    }

    public function description(): string
    {
        return 'A subdomain and API key for Acme.';
    }

    public function fields(): array
    {
        return [
            CredentialField::text('subdomain', 'Subdomain'),
            CredentialField::secret('api_key', 'API key'),
        ];
    }
}
