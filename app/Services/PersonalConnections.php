<?php

namespace App\Services;

use App\Models\Credential;
use App\Models\Execution;
use App\Models\PersonalConnection;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Makes a credential that acts as a person, such as OIDC token exchange, act as
 * the person a run acts as: who started it, or who started the run that
 * started it.
 *
 * The other service then decides what that person may see and do, and a
 * refusal there fails the step like any other error. Nothing falls back to
 * someone else's account: a run nobody started (a schedule, a webhook), a
 * person whose sign-in can't be used, and a person who has since left the
 * workspace all fail the step, with a message that says what to do.
 *
 * The first time a run uses a person's connection is written to the audit
 * log, so people can see which workflows acted as them.
 */
class PersonalConnections
{
    public function __construct(protected OidcTokenExchange $exchange) {}

    /**
     * The credential as the run should use it: a shared one as it is, one
     * that acts as a person as a copy holding that person's own token.
     *
     * @throws RuntimeException with a message for people when the run can't act as anyone with it
     */
    public function resolve(Credential $credential, Execution $execution): Credential
    {
        if (! $credential->actsAsPerson()) {
            return $credential;
        }

        $user = $execution->acts_as === null ? null : User::query()->find($execution->acts_as);
        $workspace = $credential->workspace;

        if (! $user) {
            throw new RuntimeException(__('credentials.oidc_exchange.run_has_no_person', ['name' => $credential->description]));
        }

        if ($user->roleIn($workspace) === null || ! $user->isActiveIn($workspace->organization_id)) {
            throw new RuntimeException(__('credentials.oidc_exchange.person_left_workspace', ['person' => $user->name, 'name' => $credential->description]));
        }

        $connection = $this->connection($credential, $user);

        if (Cache::add("personal-connection-used:{$execution->id}:{$credential->id}", true, now()->addDay())) {
            Audit::record('credential.used_as_person', $credential, $workspace, [
                'execution_id' => $execution->id,
                'workflow' => $execution->workflow->name,
            ], actor: $user);
        }

        return $credential->actingWith($connection);
    }

    /**
     * The person's own connection to the credential, with a working token.
     *
     * @throws RuntimeException when their sign-in can't be used for it
     */
    public function connection(Credential $credential, User $user): PersonalConnection
    {
        return $this->exchange->connection($credential, $user);
    }
}
