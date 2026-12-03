<?php

namespace App\Services;

use App\Engine\Editor\WorkflowExport;
use App\Engine\Graph\WorkflowGraph;
use App\Enums\ConcurrencyPolicy;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * One-click install of a workflow posted from another site, such as an example
 * on the marketing pages. Browsers leave the session cookie off a cross-site
 * POST, so the posted definition is held under a one-time token until the
 * user, signed in, picks a workspace for it. It installs as an unpublished
 * draft, which the editor asks them to keep or cancel.
 */
class WorkflowInstalls
{
    public const MAX_BYTES = 1024 * 1024;

    /**
     * Workflows installed this session that the editor still asks to keep or cancel.
     */
    protected const PENDING_SESSION_KEY = 'pending_workflow_installs';

    protected const CACHE_PREFIX = 'workflow_install:';

    protected const TTL_MINUTES = 60;

    public function __construct(protected Workflows $workflows) {}

    /**
     * Hold a definition, in the format workflows export in, and return the token to install it with.
     *
     * @throws ValidationException when $json is not in that format
     */
    public function hold(string $json): string
    {
        WorkflowExport::parse($json);

        $token = Str::random(40);
        Cache::put(self::CACHE_PREFIX.$token, $json, now()->addMinutes(self::TTL_MINUTES));

        return $token;
    }

    /**
     * What the token holds, or null once it has expired or been installed.
     *
     * @return array{name: string, description: string|null, concurrency: ConcurrencyPolicy, retention_days: int|null, graph: WorkflowGraph}|null
     */
    public function held(string $token): ?array
    {
        $json = Cache::get(self::CACHE_PREFIX.$token);

        return is_string($json) ? WorkflowExport::parse($json) : null;
    }

    /**
     * The workspaces $user can install workflows in, the one they last used first.
     *
     * @return Collection<int, Workspace>
     */
    public function workspacesFor(User $user): Collection
    {
        return $user->accessibleWorkspaces()
            ->filter(fn (Workspace $workspace) => $user->can('edit-workflows', $workspace))
            ->sortByDesc(fn (Workspace $workspace) => $workspace->id === $user->current_workspace_id)
            ->values()
            ->toBase();
    }

    /**
     * Install what the token holds in $workspace, once. Null when the token
     * has expired or was already installed.
     */
    public function install(string $token, Workspace $workspace, User $user): ?Workflow
    {
        $json = Cache::pull(self::CACHE_PREFIX.$token);

        if (! is_string($json)) {
            return null;
        }

        $workflow = $this->workflows->import($workspace, WorkflowExport::parse($json), $user);
        session()->push(self::PENDING_SESSION_KEY, $workflow->id);

        return $workflow;
    }

    /**
     * Whether $workflow was installed this session and not yet kept or cancelled.
     */
    public function isPending(Workflow $workflow): bool
    {
        return in_array($workflow->id, session(self::PENDING_SESSION_KEY, []), true);
    }

    public function forget(Workflow $workflow): void
    {
        session()->put(self::PENDING_SESSION_KEY, array_values(array_diff(session(self::PENDING_SESSION_KEY, []), [$workflow->id])));
    }
}
