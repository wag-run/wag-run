<?php

namespace App\Support;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Database\Eloquent\Builder;

/**
 * Finds accounts by credentials, such as the email for a password reset,
 * among shared accounts only: a managed account has no password and shares
 * its email with the person's shared account. Sessions and tokens, which
 * find an account by its ID, reach both.
 */
class SharedAccountUserProvider extends EloquentUserProvider
{
    /**
     * @param  array<string, mixed>  $credentials
     */
    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials)
    {
        $credentials = array_filter($credentials, fn ($key) => ! str_contains($key, 'password'), ARRAY_FILTER_USE_KEY);

        if ($credentials === []) {
            return null;
        }

        return parent::retrieveByCredentials([
            ...$credentials,
            'shared' => fn (Builder $query) => $query->whereNull('managed_by_organization_id'),
        ]);
    }
}
