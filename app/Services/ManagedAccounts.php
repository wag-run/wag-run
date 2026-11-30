<?php

namespace App\Services;

use App\Models\OidcIdentity;
use App\Models\OidcProvider;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Accounts that belong to one organization ({@see User::managingOrganization()}).
 *
 * On the hosted version an organization's provider may only reach accounts
 * at the email domains it owns. For anyone else it signs in, the
 * organization gets an account of its own: their shared account, which they
 * may use in other organizations, is never linked to its provider.
 */
class ManagedAccounts
{
    /**
     * Whether someone the provider signs in at this email needs an account
     * managed by its organization rather than their shared one.
     */
    public function needed(OidcProvider $provider, ?string $email): bool
    {
        return ! config('app.self_hosted') && ! $provider->ownsEmail($email);
    }

    /**
     * Create a managed account, with no membership yet: accepting an
     * invitation gives it its roles. Its email counts as verified, because
     * the account is the organization's own and its provider vouched for it.
     */
    public function create(OidcProvider $provider, string $email, string $name): User
    {
        $user = new User;
        $user->forceFill([
            'name' => $name,
            'email' => Str::lower(trim($email)),
            'password' => Str::password(40),
            'managed_by_organization_id' => $provider->organization_id,
            'email_verified_at' => now(),
        ])->save();

        Audit::record('auth.managed_account_created', $user, metadata: ['provider' => $provider->name], label: $user->email, actor: $user, organization: $provider->organization);

        return $user;
    }

    /**
     * Move a shared account's membership of the provider's organization onto
     * a new managed account: their role, their workspace access, and what
     * they own or did in its workspaces. The shared account leaves the
     * organization, and its links to the organization's providers end. The
     * audit log keeps the shared account as the actor of past changes.
     *
     * @throws RuntimeException when they're deactivated there
     */
    public function moveMembership(OidcProvider $provider, User $shared): User
    {
        $organizationId = $provider->organization_id;
        $membership = $shared->membershipIn($organizationId);

        if (! $membership || $membership->deactivated_at !== null) {
            throw new RuntimeException(__('oidc.this_account_has_been_deactivated'));
        }

        return DB::transaction(function () use ($provider, $shared, $organizationId, $membership) {
            $managed = $this->create($provider, $shared->email, $shared->name);

            $managed->organizations()->attach($organizationId, [
                'role' => $membership->role->value,
                'first_workspace_at' => $membership->first_workspace_at,
            ]);

            $workspaceIds = DB::table('workspaces')->where('organization_id', $organizationId)->select('id');
            $workflowIds = DB::table('workflows')->whereIn('workspace_id', $workspaceIds)->select('id');

            foreach ([
                ['workspace_user', 'user_id', 'workspace_id', $workspaceIds],
                ['workflows', 'owner_id', 'workspace_id', $workspaceIds],
                ['workflow_versions', 'created_by', 'workflow_id', $workflowIds],
                ['executions', 'triggered_by', 'workspace_id', $workspaceIds],
                ['executions', 'cancelled_by', 'workspace_id', $workspaceIds],
                ['assignments', 'assignee_id', 'workspace_id', $workspaceIds],
                ['assignments', 'responded_by', 'workspace_id', $workspaceIds],
            ] as [$table, $column, $scope, $ids]) {
                DB::table($table)->where($column, $shared->id)->whereIn($scope, $ids)->update([$column => $managed->id]);
            }

            $shared->organizations()->detach($organizationId);

            OidcIdentity::query()
                ->where('user_id', $shared->id)
                ->whereIn('oidc_provider_id', $provider->organization->oidcProviders()->select('id'))
                ->delete();

            if ($shared->current_organization_id === $organizationId) {
                $shared->forceFill(['current_organization_id' => null, 'current_workspace_id' => null])->save();
            }

            Audit::record('auth.managed_account_moved', $managed, metadata: ['provider' => $provider->name], label: $managed->email, actor: $managed, organization: $provider->organization);

            return $managed;
        });
    }
}
