<?php

namespace App\Http\Controllers\Workflows;

use App\Engine\Definitions\Field;
use App\Engine\Editor\ConfigForm;
use App\Engine\Editor\McpToolSchema;
use App\Engine\Editor\NodeRenamer;
use App\Engine\Graph\GraphNode;
use App\Engine\Masking\MaskPath;
use App\Engine\PreviewableTrigger;
use App\Engine\RetryPolicy;
use App\Enums\NodeKind;
use App\Models\DelegatedAccess;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Services\AiModels;
use App\Services\DelegatedTokens;
use App\Services\McpServers;
use App\Services\OAuthConnections;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use InvalidArgumentException;
use Laravel\Mcp\Client\Primitives\Tool;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The selected node's settings panel: its fields, name, ID, behaviour and
 * masking, and the helpers beside some fields (Check now, loading an MCP
 * server's tools or an AI provider's models, connecting an account).
 *
 * The panel is kept in the session: a change is merged into it, saved to the draft, and refused
 * when someone else has changed the node since the panel loaded it.
 */
class NodeSettingsController extends EditorController
{
    /**
     * Save the panel's fields. Only the keys sent change: form fields
     * replace the panel's one by one.
     */
    public function update(Request $request, Workspace $workspace, Workflow $workflow, string $node): RedirectResponse
    {
        Gate::authorize('edit-workflows', $workspace);

        $panel = $this->panelFor($workflow, $node);
        $retryEnabled = $request->has('retryEnabled') ? $request->boolean('retryEnabled') : $panel['retryEnabled'];
        $retry = [...$panel['retry'], ...(array) $request->input('retry', [])];

        // Turning retries on starts at three; turning them off saves none.
        if ($retryEnabled !== $panel['retryEnabled']) {
            $retry['max_retries'] = $retryEnabled ? max(1, (int) $retry['max_retries'] ?: 3) : 0;
        }

        $panel = [
            ...$panel,
            'form' => array_replace($panel['form'], (array) $request->input('form', [])),
            'nodeName' => $request->has('nodeName') ? (string) $request->input('nodeName') : $panel['nodeName'],
            'retry' => $retry,
            'retryEnabled' => $retryEnabled,
            'errorPath' => $request->has('errorPath') ? $request->boolean('errorPath') : $panel['errorPath'],
            'waitForAll' => $request->has('waitForAll') ? $request->boolean('waitForAll') : $panel['waitForAll'],
        ];

        $this->putPanel($workflow, $panel);
        $this->saveSelected($workflow);

        return $this->backToEditor($workspace, $workflow, $node);
    }

    /**
     * Give the node the ID typed in, moving its connections and rewriting
     * every reference to it in the draft.
     */
    public function rename(Request $request, Workspace $workspace, Workflow $workflow, string $node, NodeRenamer $renamer): RedirectResponse
    {
        Gate::authorize('edit-workflows', $workspace);

        $this->panelFor($workflow, $node);
        $newId = trim((string) $request->input('newNodeId'));
        $graph = $workflow->draft();

        if ($problem = $renamer->check($graph, $node, $newId)) {
            throw ValidationException::withMessages(['newNodeId' => $problem]);
        }

        if ($newId === $node) {
            return $this->backToEditor($workspace, $workflow, $node);
        }

        if (! $this->save($workflow, $renamer->rename($graph, $node, $newId))) {
            return $this->backToEditor($workspace, $workflow, $node);
        }

        $this->selectNode($workflow, $newId);
        Inertia::flash('selectNodes', [$newId]);
        Inertia::flash('toast', ['text' => __('workflows.edit.id_changed_to', ['from' => $node, 'to' => $newId]), 'variant' => 'success']);

        return $this->backToEditor($workspace, $workflow, $newId);
    }

    /**
     * Add a row to a list field. $field is the field's name, or, for a list
     * inside a row such as a tool's arguments, "field.row.subfield".
     */
    public function addRow(Request $request, Workspace $workspace, Workflow $workflow, string $node): RedirectResponse
    {
        $panel = $this->panelFor($workflow, $node, (array) $request->input('form', []));
        $field = (string) $request->input('field');
        $definition = $this->listDefinition($this->definitionOf($workflow->draft()->node($node)), $field);

        if (! $definition) {
            return $this->backToEditor($workspace, $workflow, $node);
        }

        $form = $panel['form'];
        $rows = (array) data_get($form, $field, []);
        $rows[] = $definition->type === Field::KEY_VALUE
            ? ['key' => '', 'value' => '']
            : collect($definition->fields)->mapWithKeys(fn (Field $sub) => [$sub->name => match (true) {
                $sub->type === Field::BOOLEAN => (bool) $sub->default,
                $sub->type === Field::LIST => [],
                default => $sub->default ?? '',
            }])->all();
        data_set($form, $field, $rows);

        $this->putPanel($workflow, [...$panel, 'form' => $form]);

        // A new row of a folding list opens, so it can be filled in.
        if ($definition->foldRows) {
            Inertia::flash('openRow', $field.'.'.array_key_last($rows));
        }

        $this->saveSelected($workflow);

        return $this->backToEditor($workspace, $workflow, $node);
    }

    public function removeRow(Request $request, Workspace $workspace, Workflow $workflow, string $node): RedirectResponse
    {
        $panel = $this->panelFor($workflow, $node, (array) $request->input('form', []));
        $field = (string) $request->input('field');
        $index = (int) $request->input('index');
        $graphNode = $workflow->draft()->node($node);
        $definition = $this->definitionOf($graphNode);

        if (! $this->listDefinition($definition, $field)) {
            return $this->backToEditor($workspace, $workflow, $node);
        }

        $moves = $definition && ! str_contains($field, '.') ? $definition->portsAfterRowRemoved($field, $index, $graphNode->config) : [];

        if ($moves !== [] && $request->user()->can('edit-workflows', $workspace)) {
            $this->save($workflow, $this->graphWithMovedPorts($workflow->draft(), $node, $moves));
        }

        $form = $this->panel($workflow)['form'] ?? $panel['form'];
        $rows = (array) data_get($form, $field, []);
        unset($rows[$index]);
        data_set($form, $field, array_values($rows));

        $this->putPanel($workflow, [...($this->panel($workflow) ?? $panel), 'form' => $form]);
        Inertia::flash('removedRow', ['field' => $field, 'index' => $index]);
        $this->saveSelected($workflow);

        return $this->backToEditor($workspace, $workflow, $node);
    }

    /**
     * Add the typed path to the node's "Always mask" or "Never mask" list.
     */
    public function addMaskPath(Request $request, Workspace $workspace, Workflow $workflow, string $node): RedirectResponse
    {
        Gate::authorize('edit-workflows', $workspace);
        $list = (string) $request->input('list');
        abort_unless(in_array($list, ['always', 'never'], true), 404);

        try {
            $path = MaskPath::parse((string) $request->input('path', ''))->toString();
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(["newMaskPath.{$list}" => $e->getMessage()]);
        }

        $this->panelFor($workflow, $node);
        $this->changeMasking($workflow, $node, $list, $path, adding: true);
        Inertia::flash('maskPathAdded', $list);

        return $this->backToEditor($workspace, $workflow, $node);
    }

    public function removeMaskPath(Request $request, Workspace $workspace, Workflow $workflow, string $node): RedirectResponse
    {
        Gate::authorize('edit-workflows', $workspace);
        $list = (string) $request->input('list');
        abort_unless(in_array($list, ['always', 'never'], true), 404);

        $this->panelFor($workflow, $node);
        $path = $workflow->draft()->node($node)->masking[$list][(int) $request->input('index')] ?? null;

        if ($path !== null) {
            $this->changeMasking($workflow, $node, $list, $path, adding: false);
        }

        return $this->backToEditor($workspace, $workflow, $node);
    }

    /**
     * Stop masking one of the places masked in the last run, by a name or
     * by what its value looks like, by adding its path to "Never mask".
     */
    public function dontMask(Request $request, Workspace $workspace, Workflow $workflow, string $node): RedirectResponse
    {
        Gate::authorize('edit-workflows', $workspace);

        $this->panelFor($workflow, $node);
        $graphNode = $workflow->draft()->node($node);
        $definition = $this->definitionOf($graphNode);
        $row = $definition ? ((new InspectorProps($workflow, $workspace))->lastRunMasking($graphNode, $definition)['rows'][(int) $request->input('index')] ?? null) : null;

        if ($row !== null && $row['can_unmask'] && ! $row['never']) {
            $this->changeMasking($workflow, $node, 'never', $row['path'], adding: true);
        }

        return $this->backToEditor($workspace, $workflow, $node);
    }

    /**
     * Ask what the trigger listens to, with the settings in the panel, and
     * show what a check would find. It starts no runs and changes nothing.
     */
    public function check(Request $request, Workspace $workspace, Workflow $workflow, string $node): RedirectResponse
    {
        Gate::authorize('edit-workflows', $workspace);

        $panel = $this->panelFor($workflow, $node, (array) $request->input('form', []));
        $definition = $this->definitionOf($workflow->draft()->node($node));

        if (! $definition instanceof PreviewableTrigger) {
            return $this->backToEditor($workspace, $workflow, $node);
        }

        try {
            $result = $definition->preview(ConfigForm::toConfig($definition, $panel['form']), $workspace);
        } catch (RuntimeException $e) {
            $result = ['error' => $e->getMessage()];
        }

        Inertia::flash('triggerCheck', ['node' => $node, 'result' => $result]);

        return $this->backToEditor($workspace, $workflow, $node);
    }

    /**
     * List the tools of the MCP server the node names, so one can be
     * picked. The server is called with the node's authentication setting,
     * so it needs a URL without placeholders.
     */
    public function mcpTools(Request $request, Workspace $workspace, Workflow $workflow, string $node, McpServers $servers): RedirectResponse
    {
        Gate::authorize('edit-workflows', $workspace);

        $panel = $this->panelFor($workflow, $node, (array) $request->input('form', []));
        abort_unless(collect($this->definitionOf($workflow->draft()->node($node))?->inputs() ?? [])->contains(fn (Field $field) => $field->type === Field::MCP_TOOL), 404);

        $url = trim((string) ($panel['form']['server_url'] ?? ''));
        $credentialId = (string) ($panel['form']['credential'] ?? '');
        $result = ['node' => $node, 'tools' => null, 'error' => null];

        if ($url === '' || str_contains($url, '{{')) {
            $result['error'] = __('workflows.editor.mcp_tools.needs_a_url');
        } else {
            try {
                $credential = match (true) {
                    $credentialId === '' => null,
                    DelegatedAccess::idFromReference($credentialId) !== null => app(DelegatedTokens::class)->credentialForEditor($credentialId, $workspace, $request->user()),
                    default => $workspace->credentials()->find($credentialId),
                };

                $result['tools'] = (object) collect($servers->tools($workspace, $url, $credential))
                    ->sortKeys()
                    ->map(fn (Tool $tool) => McpToolSchema::describe($tool))
                    ->all();
            } catch (RuntimeException $e) {
                $result['error'] = $e->getMessage();
            }
        }

        Inertia::flash('mcpTools', $result);

        return $this->backToEditor($workspace, $workflow, $node);
    }

    /**
     * List the models the node's AI provider key can use, so one can be
     * picked.
     */
    public function aiModels(Request $request, Workspace $workspace, Workflow $workflow, string $node, AiModels $models): RedirectResponse
    {
        Gate::authorize('edit-workflows', $workspace);

        $panel = $this->panelFor($workflow, $node, (array) $request->input('form', []));
        abort_unless(collect($this->definitionOf($workflow->draft()->node($node))?->inputs() ?? [])->contains(fn (Field $field) => $field->type === Field::AI_MODEL), 404);

        $result = ['node' => $node, 'models' => null, 'error' => null];
        $credential = $workspace->credentials()->find((string) ($panel['form']['credential'] ?? ''));

        if (! $credential) {
            $result['error'] = __('workflows.editor.ai_models.needs_a_key');
        } else {
            try {
                $result['models'] = (object) $models->models($workspace, $credential);
            } catch (RuntimeException $e) {
                $result['error'] = $e->getMessage();
            }
        }

        Inertia::flash('aiModels', $result);

        return $this->backToEditor($workspace, $workflow, $node);
    }

    /**
     * Connect a new account for the node's account field, such as a GitHub
     * account: off to the provider, and back to this node with the new
     * setting filled in.
     */
    public function connectAccount(Request $request, Workspace $workspace, Workflow $workflow, string $node, OAuthConnections $connections): Response
    {
        Gate::authorize('edit-workflows', $workspace);
        Gate::authorize('manage-credentials', $workspace);

        $this->panelFor($workflow, $node);
        $fieldName = (string) $request->input('field');
        $field = collect($this->definitionOf($workflow->draft()->node($node))?->inputs() ?? [])->first(fn (Field $field) => $field->name === $fieldName && $field->type === Field::CREDENTIAL);
        $type = $field?->connectableOAuthType();

        abort_unless($type && $type->isConfigured(), 404);

        return Inertia::location($connections->beginForNode($type, $workflow, $node, $fieldName, $request->user()));
    }

    /**
     * The panel for this node, opening it if another node's was open, with
     * the fields sent merged in.
     *
     * @param  array<string, mixed>  $form
     * @return array<string, mixed>
     */
    protected function panelFor(Workflow $workflow, string $node, array $form = []): array
    {
        abort_unless($workflow->draft()->has($node), 404);

        if (($this->panel($workflow)['node'] ?? null) !== $node) {
            $this->selectNode($workflow, $node);
        }

        $panel = $this->panel($workflow);

        if ($form !== []) {
            $panel['form'] = array_replace($panel['form'], $form);
            $this->putPanel($workflow, $panel);
        }

        return $panel;
    }

    /**
     * Save the panel to the selected node, refusing when someone else has
     * changed the node since the panel loaded it.
     */
    protected function saveSelected(Workflow $workflow): void
    {
        Gate::authorize('edit-workflows', $workflow->workspace);

        $panel = session($this->sessionKey($workflow, 'panel'));
        $graph = $workflow->draft();
        $node = is_array($panel) && $graph->has($panel['node']) ? $graph->node($panel['node']) : null;

        if (is_array($panel) && ! $this->selectedNodeIsCurrent($workflow)) {
            $this->refuseAsChanged($workflow, $node ? __('workflows.edit.node_changed_so_not_saved') : __('workflows.edit.node_deleted_so_not_saved'));

            return;
        }

        $definition = $this->definitionOf($node);

        if (! $node || ! $definition) {
            return;
        }

        Validator::make($panel, [
            'nodeName' => ['required', 'string', 'max:100'],
            'retry.max_retries' => ['nullable', 'integer', 'min:0', 'max:'.RetryPolicy::MAX_RETRIES],
            'retry.backoff_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
        ])->validate();

        $config = ConfigForm::toConfig($definition, $panel['form'], $this->fieldFacts($workflow, $definition, $panel['form']));

        foreach ($definition->inputs() as $field) {
            if ($field->optionsWhen !== []) {
                $panel['form'][$field->name] = $config[$field->name] ?? $field->default;
            }
        }

        $retry = (int) $panel['retry']['max_retries'] > 0
            ? ['max_retries' => (int) $panel['retry']['max_retries'], 'backoff_seconds' => (int) ($panel['retry']['backoff_seconds'] ?? RetryPolicy::DEFAULT_BACKOFF_SECONDS)]
            : null;

        // A node still called by its type's label keeps following that
        // label when a setting changes it, such as While loop to Do while loop.
        if ($panel['nodeName'] === $definition->labelFor($node->config)) {
            $panel['nodeName'] = $definition->labelFor($config);
        }

        $errorPath = $panel['errorPath'] && $definition->hasErrorPort();
        $newPorts = $definition->ports($config);
        $outputsChanged = $definition->ports($node->config) !== $newPorts || $errorPath !== $node->errorPath;
        $updated = new GraphNode($node->id, $node->type, $panel['nodeName'], $config, $retry, $node->position, $errorPath, $panel['waitForAll'] && $definition->kind() === NodeKind::Action && ! $definition->joinsBranches(), $node->masking);

        $graph = $graph->withNode($updated);

        if ($outputsChanged) {
            $graph = $graph->withoutEdgesFromPortsOtherThan($node->id, $errorPath ? [...$newPorts, 'error'] : $newPorts);
        }

        $this->putPanel($workflow, $panel);
        $this->save($workflow, $graph);
    }

    /**
     * Add a path to, or remove it from, one of the node's masking lists,
     * and note it in the workspace's audit log.
     */
    protected function changeMasking(Workflow $workflow, string $nodeId, string $list, string $path, bool $adding): void
    {
        $node = $workflow->draft()->node($nodeId);
        $lists = ['always' => $node->masking['always'] ?? [], 'never' => $node->masking['never'] ?? []];

        if ($adding === in_array($path, $lists[$list], true)) {
            return;
        }

        $lists[$list] = $adding ? [...$lists[$list], $path] : array_values(array_diff($lists[$list], [$path]));

        if (! $this->save($workflow, $workflow->draft()->withNode($node->withMasking($lists['always'], $lists['never'])))) {
            return;
        }

        Audit::record($adding ? 'workflow.masking_added' : 'workflow.masking_removed', $workflow, $workflow->workspace, [
            'node' => $node->id,
            'list' => $list,
            'path' => $path,
        ]);
    }
}
