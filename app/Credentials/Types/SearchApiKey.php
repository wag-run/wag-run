<?php

namespace App\Credentials\Types;

use App\Credentials\CredentialField;
use App\Credentials\CredentialType;

/**
 * An API key for a search service, used by the Web search node.
 */
class SearchApiKey extends CredentialType
{
    public function key(): string
    {
        return 'search_api_key';
    }

    public function label(): string
    {
        return __('credentials.search_api_key.search_api_key');
    }

    public function description(): string
    {
        return __('credentials.search_api_key.api_key_for_a_search_service');
    }

    public function fields(): array
    {
        return [
            CredentialField::secret('api_key', __('credentials.search_api_key.api_key')),
        ];
    }
}
