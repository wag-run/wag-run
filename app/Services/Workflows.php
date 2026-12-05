<?php

namespace App\Services;

use App\Engine\Editor\WorkflowExport;
use App\Engine\Graph\GraphValidator;
use App\Engine\Graph\StoreReferenceValidator;
use App\Engine\Graph\VariableValidator;
use App\Engine\Graph\WorkflowGraph;
use App\Engine\ImportedApis;
use App\Engine\NodePackages;
use App\Engine\Plugins\Plugins;
use App\Enums\ConcurrencyPolicy;
use App\Exceptions\DraftChanged;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowVersion;
use App\Models\Workspace;
use App\Support\Audit;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Drafts, publishing, version history and rollback. Edits stay in the draft
 * until an editor or admin publishes; each publish is a new immutable version.
 */
class Workflows
{
    public function __construct(
        protected GraphValidator $validator,
        protected StoreReferenceValidator $storeReferences,
        protected VariableValidator $variables,
        protected TriggerSync $triggers,
        protected NodePackages $packages,
        protected ImportedApis $importedApis,
        protected Plugins $plugins,
    ) {}

    public function create(Workspace $workspace, string $name, User $owner, ?WorkflowGraph $graph = null): Workflow
    {
        $workflow = $workspace->workflows()->create([
            'name' => $name,
            'owner_id' => $owner->id,
            'draft_graph' => ($graph ?? WorkflowGraph::empty())->toArray(),
        ]);

        Audit::record('workflow.created', $workflow, $workspace);

        return $workflow;
    }

    /**
     * Create a workflow from what an exported file holds, as an unpublished
     * draft. Authentication settings of another workspace are left empty.
     *
     * @param  array{name: string, description: string|null, concurrency: ConcurrencyPolicy, retention_days: int|null, graph: WorkflowGraph}  $export  as {@see WorkflowExport::fromArray()} reads it
     */
    public function import(Workspace $workspace, array $export, User $owner): Workflow
    {
        $workflow = $this->create($workspace, $export['name'], $owner, WorkflowExport::withOwnCredentials($export['graph'], $workspace));
        $workflow->forceFill([
            'description' => $export['description'],
            'concurrency' => $export['concurrency'],
            'retention_days' => $export['retention_days'],
        ])->save();

        Audit::record('workflow.imported', $workflow, $workspace);

        return $workflow;
    }

    /**
     * Save the draft, on top of the revision the given workflow was loaded at.
     *
     * @throws DraftChanged when someone else saved the draft in the meantime
     */
    public function saveDraft(Workflow $workflow, WorkflowGraph $graph, ?User $editor = null): void
    {
        DB::transaction(function () use ($workflow, $graph, $editor): void {
            $saved = Workflow::query()->whereKey($workflow->getKey())->lockForUpdate()->value('draft_revision');

            if ((int) $saved !== $workflow->draft_revision) {
                throw new DraftChanged;
            }

            $workflow->forceFill([
                'draft_graph' => $graph->toArray(),
                'draft_updated_at' => now(),
                'draft_updated_by' => ($editor ?? Auth::user())?->id,
            ])->save();
        });
    }

    /**
     * Publish the draft as the next version. New runs use it; runs already in
     * progress stay on the version they started with.
     *
     * @throws ValidationException when the draft cannot run
     */
    public function publish(Workflow $workflow, ?User $publisher = null, ?string $note = null): WorkflowVersion
    {
        $graph = $workflow->draft();
        $errors = $this->problems($workflow, $graph);

        if ($errors !== []) {
            throw ValidationException::withMessages(['graph' => $errors]);
        }

        return DB::transaction(function () use ($workflow, $graph, $publisher, $note) {
            $version = $this->newVersion($workflow, $graph, $publisher, $note);

            Audit::record('workflow.published', $workflow, $workflow->workspace, ['version' => $version->number]);

            return $version;
        });
    }

    /**
     * Roll back by publishing an earlier version's graph as a new version, so
     * history stays linear. The draft is reset to match.
     */
    public function rollback(Workflow $workflow, WorkflowVersion $target, ?User $publisher = null): WorkflowVersion
    {
        if ($target->workflow_id !== $workflow->id) {
            throw ValidationException::withMessages(['version' => __('workflows.that_version_belongs_to_another')]);
        }

        return DB::transaction(function () use ($workflow, $target, $publisher) {
            $version = $this->newVersion($workflow, $target->toGraph(), $publisher, __('workflows.rollback_to_version_number', ['number' => $target->number]));

            $workflow->forceFill(['draft_graph' => $target->graph, 'draft_updated_at' => now(), 'draft_updated_by' => $publisher?->id])->save();

            Audit::record('workflow.rolled_back', $workflow, $workflow->workspace, ['to' => $target->number, 'version' => $version->number]);

            return $version;
        });
    }

    /**
     * Throw away unpublished edits: the draft goes back to the published
     * version. Nothing happens to a workflow that was never published.
     */
    public function discardDraft(Workflow $workflow): void
    {
        $published = $workflow->publishedVersion;

        if (! $published) {
            return;
        }

        $workflow->forceFill(['draft_graph' => $published->graph, 'draft_updated_at' => now(), 'draft_updated_by' => Auth::id()])->save();

        Audit::record('workflow.draft_discarded', $workflow, $workflow->workspace, ['version' => $published->number]);
    }

    /**
     * A frozen copy of the draft for a test run to pin to. The latest copy is
     * reused while the draft has not changed since.
     *
     * @throws ValidationException when the draft cannot run
     */
    public function draftSnapshot(Workflow $workflow, ?User $user = null): WorkflowVersion
    {
        $graph = $workflow->draft();
        $errors = $this->problems($workflow, $graph);

        if ($errors !== []) {
            throw ValidationException::withMessages(['graph' => $errors]);
        }

        $latest = $workflow->draftSnapshots()->latest('id')->first();

        if ($latest && $latest->graph == $graph->toArray()) {
            return $latest;
        }

        return $workflow->draftSnapshots()->create([
            'is_draft' => true,
            'graph' => $graph->toArray(),
            'created_by' => $user?->id,
        ]);
    }

    public function delete(Workflow $workflow): void
    {
        Audit::record('workflow.deleted', $workflow, $workflow->workspace, label: $workflow->name);

        app(WorkflowFiles::class)->deleteForExecutions($workflow->executions()->pluck('id'));
        $this->triggers->forget($workflow);
        $workflow->delete();
    }

    protected function newVersion(Workflow $workflow, WorkflowGraph $graph, ?User $publisher, ?string $note): WorkflowVersion
    {
        Workflow::query()->lockForUpdate()->find($workflow->id);

        $number = (int) $workflow->versions()->max('number') + 1;

        $version = $workflow->versions()->create([
            'number' => $number,
            'graph' => $graph->toArray(),
            'plugin_versions' => $this->plugins->pinsFor($graph, $workflow->workspace->organization) ?: null,
            'created_by' => $publisher?->id,
            'note' => $note,
        ]);

        $workflow->forceFill(['published_version_id' => $version->id])->save();
        $workflow->setRelation('publishedVersion', $version);

        $this->triggers->sync($workflow);

        return $version;
    }

    /**
     * What stops the graph from running: nodes from a package that is turned
     * off, problems with its shape and its nodes' settings, with its
     * workflow variables, and with its use of the workspace's data store.
     *
     * @return list<string>
     */
    public function problems(Workflow $workflow, WorkflowGraph $graph): array
    {
        $organization = $workflow->workspace->organization;
        $turnedOff = [];

        foreach ($graph->nodes as $node) {
            $unavailable = $this->importedApis->unavailableBecause($node->type, $organization)
                ?? $this->plugins->unavailableBecause($node->type, $organization);

            if ($unavailable === 'unknown') {
                $turnedOff[] = __('workflows.editor.node_name_has_an_unknown', ['name' => $node->name, 'type' => $node->type]);
            } elseif ($unavailable === 'disabled') {
                $turnedOff[] = __('workflows.editor.node_name_action_disabled', ['name' => $node->name]);
            } elseif ($package = $this->packages->turnedOffFor($node->type, $organization)) {
                $turnedOff[] = __('workflows.editor.node_name_package_disabled', ['name' => $node->name, 'package' => $package]);
            }
        }

        return [
            ...$turnedOff,
            ...$this->validator->validate($graph),
            ...$this->variables->validate($graph),
            ...$this->storeReferences->validate($graph, $workflow->workspace),
        ];
    }
}
