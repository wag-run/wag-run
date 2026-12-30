<?php

namespace App\Support;

use App\Models\OrganizationMembership;
use App\Models\User;

/**
 * Who belongs to which organization, looked up once per request or job.
 * A page asks many times (the sidebar, the user menu, every permission
 * check), so each answer is kept and handed out again. Saving or deleting
 * a membership, or rolling back a transaction, forgets every answer, so a
 * change is seen straight away. It's scoped, so it starts empty for every
 * request and every queued job.
 *
 * Read it through {@see User::membershipIn()}.
 */
class OrganizationMemberships
{
    /**
     * @var array<string, OrganizationMembership|null>
     */
    protected array $memberships = [];

    public function find(string $organizationId, string $userId): ?OrganizationMembership
    {
        $key = $organizationId.'|'.$userId;

        if (! array_key_exists($key, $this->memberships)) {
            $this->memberships[$key] = OrganizationMembership::query()
                ->where('organization_id', $organizationId)
                ->where('user_id', $userId)
                ->first();
        }

        return $this->memberships[$key];
    }

    public function forget(): void
    {
        $this->memberships = [];
    }
}
