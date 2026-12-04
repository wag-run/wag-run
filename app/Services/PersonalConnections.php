<?php

namespace App\Services;

use App\Credentials\Types\OidcExchange;
use App\Models\Credential;
use App\Models\Execution;
use App\Models\PersonalConnection;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Makes a credential each person connects for themselves act as the person
 * a run acts as: who started it, or who started the run that started it.
 *
 * The other service then decides what that person may see and do, and a
 * refusal there fails the step like any other error. Nothing falls back to
 * someone else's account: a run nobody started (a schedule, a webhook), a
 * person who has not connected, and a person who has since left the
 * workspace all fail the step, with a message that says what to do.
 *
 * The first time a run uses a person's connection is written to the audit
 * log, so people can see which workflows acted as them.
 */
class PersonalConnections
{
    public function __construct(protected OAuthConnections $oauth, protected OidcTokenExchange $exchange) {}

    /**
     * The credential as the run should use it: a shared one as it is, one
     * each person connects as a copy holding the person's own tokens.
     *
     * @throws RuntimeException with a message for people when the run can't act as anyone with it
     */
    public function resolve(Credential $credential, Execution $execution): Credential
    {
        if (! $credential->isPerPerson()) {
            return $credential;
        }

        $user = $execution->acts_as === null ? null : User::query()->find($execution->acts_as);
        $workspace = $credential->workspace;

        if (! $user) {
            throw new RuntimeException(__('connections.run_has_no_person', ['name' => $credential->description]));
        }

        if ($user->roleIn($workspace) === null || ! $user->isActiveIn($workspace->organization_id)) {
            throw new RuntimeException(__('connections.person_left_workspace', ['person' => $user->name, 'name' => $credential->description]));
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
     * @throws RuntimeException when they have not connected, or their connection no longer works
     */
    public function connection(Credential $credential, User $user): PersonalConnection
    {
        if ($credential->credentialType() instanceof OidcExchange) {
            return $this->exchange->connection($credential, $user);
        }

        $connection = $this->find($credential, $user);

        if (! $connection) {
            throw new RuntimeException(__('connections.not_connected_yet', [
                'person' => $user->name,
                'name' => $credential->description,
                'url' => route('connections.edit'),
            ]));
        }

        return $this->oauth->freshen($credential, $connection);
    }

    public function find(Credential $credential, User $user): ?PersonalConnection
    {
        return PersonalConnection::query()->where('credential_id', $credential->id)->where('user_id', $user->id)->first();
    }

    /**
     * Remove a person's connection to the credential. Runs that act as
     * them fail at steps that use it until they connect again.
     */
    public function disconnect(Credential $credential, User $user): void
    {
        $connection = $this->find($credential, $user);

        if (! $connection) {
            return;
        }

        $connection->delete();
        Audit::record('credential.person_disconnected', $credential, $credential->workspace, ['type' => $credential->type], actor: $user);
    }
}
