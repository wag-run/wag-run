<?php

namespace App\Services;

use App\Engine\Editor\WorkflowExport;
use App\Engine\Engine;
use App\Engine\Graph\WorkflowGraph;
use App\Engine\ImportedApis;
use App\Engine\Node;
use App\Engine\NodeRegistry;
use App\Enums\ExecutionStatus;
use App\Enums\NodeKind;
use App\Enums\WorkspacePermission;
use App\Exceptions\DraftChanged;
use App\Models\Credential;
use App\Models\DelegatedAccess;
use App\Models\Execution;
use App\Models\Secret;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Server\Registrar;

/**
 * What the REST API and the MCP server can do, in one place: both are thin
 * wrappers around these methods, so they find, authorize and validate the
 * same way.
 *
 * Every method takes the user the request authenticated as. It checks the
 * user's workspace role, like the app does, and the token's scope: a
 * personal access token carries the scopes it was created with, and a token
 * an MCP client got through OAuth carries "mcp:use", which allows them all.
 */
class WorkflowApi
{
    public const SCOPE_WORKFLOWS_READ = 'workflows:read';

    public const SCOPE_WORKFLOWS_WRITE = 'workflows:write';

    public const SCOPE_RUNS_READ = 'runs:read';

    public const SCOPE_RUNS_WRITE = 'runs:write';

    public const SCOPE_MCP = Registrar::OAUTH_SCOPE;

    /**
     * Calls the tools of workflows published as MCP servers, and nothing
     * else: what an assistant gets when it signs in to one of them.
     */
    public const SCOPE_MCP_SERVERS = 'mcp:servers';

    public const TRIGGER_TYPE = 'api';

    public function __construct(
        protected ManualRuns $manualRuns,
        protected Engine $engine,
        protected Workflows $workflowDrafts,
        protected NodeRegistry $nodes,
        protected ImportedApis $importedApis,
    ) {}

    /**
     * Every scope a token can have, with what it allows.
     *
     * @return array<string, string>
     */
    public static function scopes(): array
    {
        return [
            self::SCOPE_WORKFLOWS_READ => __('api.scopes.workflows_read'),
            self::SCOPE_WORKFLOWS_WRITE => __('api.scopes.workflows_write'),
            self::SCOPE_RUNS_READ => __('api.scopes.runs_read'),
            self::SCOPE_RUNS_WRITE => __('api.scopes.runs_write'),
            self::SCOPE_MCP => __('api.scopes.mcp_use'),
            self::SCOPE_MCP_SERVERS => __('api.scopes.mcp_servers'),
        ];
    }

    /**
     * The scopes a person can pick for a personal access token: the API's.
     * The MCP scopes are for assistants that sign in, which a person can
     * disconnect: "mcp:use" for wag.run's own MCP server, and "mcp:servers"
     * for the servers workflows publish.
     *
     * @return array<string, string>
     */
    public static function personalTokenScopes(): array
    {
        return array_diff_key(self::scopes(), [self::SCOPE_MCP => true, self::SCOPE_MCP_SERVERS => true]);
    }

    /**
     * @return Collection<int, Workspace>
     */
    public function workspaces(User $user): Collection
    {
        $this->requireScope($user, self::SCOPE_WORKFLOWS_READ);

        return $user->accessibleWorkspaces();
    }

    /**
     * The workspace with this slug, among those the user belongs to.
     *
     * @throws ModelNotFoundException
     */
    public function workspace(User $user, string $slug): Workspace
    {
        return $user->accessibleWorkspaces()->firstWhere('slug', $slug)
            ?? throw (new ModelNotFoundException)->setModel(Workspace::class, [$slug]);
    }

    /**
     * @return Collection<int, Workflow>
     */
    public function workflows(User $user, Workspace $workspace): Collection
    {
        $this->authorize($user, self::SCOPE_WORKFLOWS_READ, WorkspacePermission::ViewWorkflows, $workspace);

        return $workspace->workflows()->with('publishedVersion')->orderBy('name')->get()
            ->each->setRelation('workspace', $workspace);
    }

    public function workflow(User $user, Workspace $workspace, string $id): Workflow
    {
        $this->authorize($user, self::SCOPE_WORKFLOWS_READ, WorkspacePermission::ViewWorkflows, $workspace);

        return $workspace->workflows()->with('publishedVersion')->findOrFail($this->uuid($id, Workflow::class))->setRelation('workspace', $workspace);
    }

    /**
     * The node types a workflow in the workspace can use, the actions and triggers of
     * the APIs its organization imported among them. Without $types,
     * a short entry for each; with them, everything about those types:
     * their settings, outputs and ports.
     *
     * @param  list<string>  $types
     * @return list<array<string, mixed>>
     *
     * @throws ValidationException when a type is unknown or not offered in the workspace
     */
    public function nodeCatalog(User $user, Workspace $workspace, array $types = []): array
    {
        $this->authorize($user, self::SCOPE_WORKFLOWS_READ, WorkspacePermission::ViewWorkflows, $workspace);

        $offered = [...$this->nodes->all(), ...$this->importedApis->nodesFor($workspace->organization)];

        if ($types === []) {
            $listed = array_filter($offered, fn (Node $node) => $node->kind() !== NodeKind::Note);

            return array_map(fn (Node $node, string $type) => [
                'type' => $type,
                'label' => $node->label(),
                'description' => $node->description(),
                'kind' => $node->kind()->value,
                'group' => implode(' › ', $node->paletteGroup()),
            ], $listed, array_keys($listed));
        }

        if ($unknown = array_values(array_diff($types, array_keys($offered)))) {
            throw ValidationException::withMessages(['types' => __('api.unknown_node_types', ['types' => implode(', ', $unknown)])]);
        }

        return array_map(
            fn (string $type) => [...Arr::except($offered[$type]->describe(), ['icon']), 'type' => $type],
            array_values(array_unique($types)),
        );
    }

    /**
     * What the workspace has for a node's people, authentication and
     * secret settings to name: its members, its authentication settings
     * and the keys of its secrets. Never a secret or authentication value.
     * Each list is there only when the user's role lets them see it.
     *
     * @return array{members?: list<array<string, mixed>>, credentials?: list<array<string, mixed>>, secrets?: list<array<string, mixed>>}
     */
    public function workspaceOptions(User $user, Workspace $workspace): array
    {
        $this->authorize($user, self::SCOPE_WORKFLOWS_READ, WorkspacePermission::ViewWorkflows, $workspace);

        $options = [];

        if ($user->hasWorkspacePermission($workspace, WorkspacePermission::ViewMembers)) {
            $options['members'] = array_values($workspace->members()->orderBy('name')->get()->map(fn (User $member) => [
                'id' => $member->id,
                'name' => $member->name,
                'email' => $member->email,
                'role' => $member->roleIn($workspace)?->value,
            ])->all());
        }

        if ($user->hasWorkspacePermission($workspace, WorkspacePermission::ViewCredentials)) {
            $options['credentials'] = array_values($workspace->credentials()->orderBy('description')->get()->map(fn (Credential $credential) => [
                'id' => $credential->id,
                'type' => $credential->type,
                'description' => $credential->description,
            ])->all());

            foreach (DelegatedAccess::availableTo($workspace) as $entry) {
                $options['credentials'][] = ['id' => $entry->reference(), 'type' => DelegatedAccess::CREDENTIAL_TYPE, 'description' => $entry->label()];
            }
        }

        if ($user->hasWorkspacePermission($workspace, WorkspacePermission::ViewSecrets)) {
            $options['secrets'] = array_values($workspace->secrets()->orderBy('key')->get()->map(fn (Secret $secret) => [
                'key' => $secret->key,
                'description' => $secret->description,
            ])->all());
        }

        return $options;
    }

    /**
     * Create a workflow from a definition, in the format workflows export
     * and import in. It starts as an unpublished draft.
     *
     * @param  array<string, mixed>  $definition
     *
     * @throws ValidationException when the definition is not in that format
     */
    public function createWorkflow(User $user, Workspace $workspace, array $definition): Workflow
    {
        $this->authorize($user, self::SCOPE_WORKFLOWS_WRITE, WorkspacePermission::EditWorkflows, $workspace);

        return $this->workflowDrafts->import($workspace, WorkflowExport::fromArray($definition), $user)
            ->setRelation('workspace', $workspace);
    }

    /**
     * Replace a workflow's draft with $graph. Nothing is published.
     *
     * @param  int  $revision  the draft_revision the change was made on top of
     * @param  array<string, mixed>  $graph  nodes, edges and variables, as in a definition
     *
     * @throws DraftChanged when the draft was saved since that revision
     * @throws ValidationException when $graph has no list of nodes
     */
    public function updateDraft(User $user, Workspace $workspace, string $workflowId, int $revision, array $graph): Workflow
    {
        $this->authorize($user, self::SCOPE_WORKFLOWS_WRITE, WorkspacePermission::EditWorkflows, $workspace);
        $workflow = $workspace->workflows()->with('publishedVersion')->findOrFail($this->uuid($workflowId, Workflow::class))->setRelation('workspace', $workspace);

        if (! is_array($graph['nodes'] ?? null) || ! is_array($graph['edges'] ?? [])) {
            throw ValidationException::withMessages(['graph' => __('workflows.editor.file_has_no_workflow_graph')]);
        }

        if ($workflow->draft_revision !== $revision) {
            throw new DraftChanged;
        }

        $this->workflowDrafts->saveDraft($workflow, WorkflowExport::withOwnCredentials(WorkflowGraph::fromArray($graph), $workspace), $user);

        return $workflow;
    }

    /**
     * What stops the workflow's draft from being published or tested.
     *
     * @return list<string>
     */
    public function draftProblems(Workflow $workflow): array
    {
        return $this->workflowDrafts->problems($workflow, $workflow->draft());
    }

    /**
     * The inputs a run of the workflow takes: its Manual trigger's fields.
     *
     * @return list<array<string, mixed>>
     */
    public function inputFields(Workflow $workflow): array
    {
        return $this->manualRuns->fields($workflow);
    }

    /**
     * Start a run of the workflow's published version.
     *
     * @param  array<string, mixed>  $input  values for the Manual trigger's fields
     * @param  Execution|null  $startedBy  the run of this install that made the request, if any
     *
     * @throws ValidationException when the workflow is disabled or not published, or the input does not match its fields
     */
    public function startRun(User $user, Workspace $workspace, string $workflowId, array $input = [], ?Execution $startedBy = null): Execution
    {
        $this->authorize($user, self::SCOPE_RUNS_WRITE, WorkspacePermission::RunWorkflows, $workspace);
        $workflow = $workspace->workflows()->with('publishedVersion')->findOrFail($this->uuid($workflowId, Workflow::class));

        if (! $workflow->is_enabled) {
            throw ValidationException::withMessages(['workflow' => __('workflows.workflow_is_disabled')]);
        }

        return $this->manualRuns->start($workflow, $user, $input, self::TRIGGER_TYPE, $startedBy)
            ->refresh()
            ->setRelations(['workspace' => $workspace, 'workflow' => $workflow]);
    }

    /**
     * Start a test run of the workflow's draft, without publishing it. It is
     * a real run: its steps send what they send and call what they call.
     *
     * @param  array<string, mixed>  $input  values for the draft's Manual trigger's fields
     * @param  array<string, mixed>  $payload  what the draft's first trigger receives, when it has no Manual trigger
     *
     * @throws ValidationException when the draft cannot run, or the input does not match its fields
     */
    public function testDraft(User $user, Workspace $workspace, string $workflowId, array $input = [], array $payload = []): Execution
    {
        $this->authorize($user, self::SCOPE_RUNS_WRITE, WorkspacePermission::EditWorkflows, $workspace);
        $this->authorize($user, self::SCOPE_RUNS_WRITE, WorkspacePermission::RunWorkflows, $workspace);
        $workflow = $workspace->workflows()->with('publishedVersion')->findOrFail($this->uuid($workflowId, Workflow::class))->setRelation('workspace', $workspace);

        return $this->manualRuns->startTest($workflow, $user, $input, $payload === [] ? null : (string) json_encode($payload))
            ->refresh()
            ->setRelations(['workspace' => $workspace, 'workflow' => $workflow]);
    }

    /**
     * The workspace's runs, newest first.
     *
     * @param  array<string, mixed>  $filters  workflow (an id), status, per_page (1-100), page
     * @return LengthAwarePaginator<int, Execution>
     *
     * @throws ValidationException when a filter is invalid
     */
    public function runs(User $user, Workspace $workspace, array $filters = []): LengthAwarePaginator
    {
        $this->authorize($user, self::SCOPE_RUNS_READ, WorkspacePermission::ViewExecutions, $workspace);

        $filters = Validator::make($filters, [
            'workflow' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::enum(ExecutionStatus::class)],
            'q' => ['nullable', 'string', 'max:200'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ])->validate();

        $runs = $workspace->executions()
            ->with('workflow')
            ->when($filters['workflow'] ?? null, fn ($query, string $workflow) => $query->where('workflow_id', $workflow))
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->search((string) ($filters['q'] ?? ''))
            ->createdBetween($filters['from'] ?? null, $filters['to'] ?? null)
            ->latest('id')
            ->paginate((int) ($filters['per_page'] ?? 25), page: (int) ($filters['page'] ?? 1));

        $runs->getCollection()->each->setRelation('workspace', $workspace);

        return $runs;
    }

    /**
     * A run with its steps.
     */
    public function run(User $user, Workspace $workspace, string $id): Execution
    {
        $this->authorize($user, self::SCOPE_RUNS_READ, WorkspacePermission::ViewExecutions, $workspace);

        return $workspace->executions()->with(['workflow', 'variables' => fn ($query) => $query->orderBy('id'), 'steps' => fn ($query) => $query->orderBy('id')])->findOrFail($this->uuid($id, Execution::class))
            ->setRelation('workspace', $workspace);
    }

    /**
     * Cancel a run that hasn't finished. A run that already finished is left
     * as it is.
     */
    public function cancelRun(User $user, Workspace $workspace, string $id): Execution
    {
        $this->authorize($user, self::SCOPE_RUNS_WRITE, WorkspacePermission::CancelExecutions, $workspace);
        $execution = $workspace->executions()->findOrFail($this->uuid($id, Execution::class));

        if ($execution->isUnfinished()) {
            $this->engine->cancel($execution, $user);
        }

        return $execution->refresh()->load(['workflow', 'variables' => fn ($query) => $query->orderBy('id'), 'steps' => fn ($query) => $query->orderBy('id')])
            ->setRelation('workspace', $workspace);
    }

    /**
     * $id, when it is a UUID; else the model is not found, without asking a
     * database that would refuse to compare a UUID column with it.
     *
     * @param  class-string<Model>  $model
     *
     * @throws ModelNotFoundException
     */
    protected function uuid(string $id, string $model): string
    {
        return Str::isUuid($id) ? $id : throw (new ModelNotFoundException)->setModel($model, [$id]);
    }

    /**
     * @throws AuthorizationException
     */
    protected function authorize(User $user, string $scope, WorkspacePermission $permission, Workspace $workspace): void
    {
        $this->requireScope($user, $scope);

        if (! $user->hasWorkspacePermission($workspace, $permission)) {
            throw new AuthorizationException(__('api.not_allowed_in_workspace'));
        }
    }

    /**
     * @throws AuthorizationException
     */
    protected function requireScope(User $user, string $scope): void
    {
        if (! $user->tokenCan($scope) && ! $user->tokenCan(self::SCOPE_MCP)) {
            throw new AuthorizationException(__('api.token_missing_scope', ['scope' => $scope]));
        }
    }
}
