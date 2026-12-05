<?php

namespace App\Engine\Graph;

use App\Engine\Definitions\Field;
use App\Engine\NodeRegistry;
use App\Engine\Nodes\Actions\RespondToMcpCall;
use App\Engine\Nodes\Actions\RespondToWebhook;
use App\Engine\Nodes\Triggers\McpServerTrigger;
use App\Engine\Nodes\Triggers\WebhookTrigger;
use App\Enums\NodeKind;
use App\Models\DelegatedAccess;

/**
 * Checks that a graph can be published and run.
 */
class GraphValidator
{
    /**
     * What a node id may look like, so templates can reference it as nodes.<id>.
     */
    public const NODE_ID_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]{0,63}$/';

    public function __construct(protected NodeRegistry $registry) {}

    /**
     * @return list<string> problems, empty when the graph is valid
     */
    public function validate(WorkflowGraph $graph): array
    {
        $errors = [];
        $triggers = 0;

        if ($graph->nodes === []) {
            return [__('workflows.editor.add_a_trigger_to_start')];
        }

        foreach ($graph->nodes as $node) {
            if ($node->id === '') {
                $errors[] = __('workflows.editor.every_node_needs_an_id');

                continue;
            }

            if (! preg_match(self::NODE_ID_PATTERN, $node->id)) {
                $errors[] = __('workflows.editor.node_id_id_must_start', ['id' => $node->id]);
            }

            if (! $this->registry->has($node->type)) {
                $errors[] = __('workflows.editor.node_name_has_an_unknown', ['name' => $node->name, 'type' => $node->type]);

                continue;
            }

            $definition = $this->registry->make($node->type);

            if ($definition->kind() === NodeKind::Trigger) {
                $triggers++;

                if ($graph->incoming($node->id) !== []) {
                    $errors[] = __('workflows.editor.trigger_name_cannot_have_incoming', ['name' => $node->name]);
                }
            }

            $inputs = $definition->inputs();

            foreach ($definition->configProblems($node->config) as $problem) {
                $errors[] = __('workflows.editor.node_name_problem', ['name' => $node->name, 'problem' => $problem]);
            }

            foreach ($inputs as $field) {
                $value = $node->config[$field->name] ?? $field->default;

                if ($field->required && $field->isVisible($node->config, $inputs) && ($value === null || $value === '' || $value === [])) {
                    $errors[] = __('workflows.editor.node_name_needs_a_value', ['name' => $node->name, 'field' => $field->label]);
                }
            }
        }

        if ($triggers === 0) {
            $errors[] = __('workflows.editor.add_a_trigger_to_start');
        }

        $webhookWaits = array_any($graph->nodes, fn (GraphNode $node) => $node->type === WebhookTrigger::type() && WebhookTrigger::waitsForResponse($node->config));

        foreach ($graph->nodes as $node) {
            if ($node->type === RespondToWebhook::type() && ! $webhookWaits) {
                $errors[] = __('workflows.editor.node_name_responds_but_no_webhook_waits', ['name' => $node->name]);
            }
        }

        $mcpServers = count(array_filter($graph->nodes, fn (GraphNode $node) => $node->type === McpServerTrigger::type()));

        if ($mcpServers > 1) {
            $errors[] = __('workflows.editor.only_one_mcp_server_trigger');
        }

        foreach ($graph->nodes as $node) {
            if ($node->type === RespondToMcpCall::type() && $mcpServers === 0) {
                $errors[] = __('workflows.editor.node_name_responds_but_no_mcp_server', ['name' => $node->name]);
            }
        }

        $callerSteps = $this->stepsActingAsTheCaller($graph);

        foreach ($graph->nodes as $node) {
            if ($node->type === McpServerTrigger::type() && $callerSteps !== [] && ! McpServerTrigger::callersArePeople($node->config)) {
                $errors[] = trans_choice('workflows.editor.steps_act_as_the_caller_but_callers_are_not_people', count($callerSteps), [
                    'count' => count($callerSteps),
                    'steps' => implode(', ', $callerSteps),
                    'name' => $node->name,
                ]);
            }
        }

        $ids = [];
        foreach ($graph->edges as $edge) {
            if (isset($ids[$edge->id])) {
                $errors[] = __('workflows.editor.connection_ids_must_be_unique', ['id' => $edge->id]);
            }
            $ids[$edge->id] = true;

            if (! $graph->has($edge->source) || ! $graph->has($edge->target)) {
                $errors[] = __('workflows.editor.connection_id_points_to_a', ['id' => $edge->id]);

                continue;
            }

            $source = $graph->node($edge->source);
            $target = $graph->node($edge->target);

            if ($this->registry->has($target->type) && $this->registry->make($target->type)->kind() === NodeKind::Note) {
                $errors[] = __('workflows.editor.notes_cannot_be_connected');
            }

            if (! $this->registry->has($source->type)) {
                continue;
            }

            $definition = $this->registry->make($source->type);
            $ports = $definition->ports($source->config);

            if ($edge->sourcePort === 'error') {
                if (! $definition->hasErrorPort()) {
                    $errors[] = __('workflows.editor.node_name_has_no_error', ['name' => $source->name]);
                }
            } elseif (! in_array($edge->sourcePort, $ports, true)) {
                $errors[] = __('workflows.editor.node_name_has_no_output', ['name' => $source->name, 'port' => $edge->sourcePort]);
            }
        }

        if ($graph->hasCycle()) {
            $errors[] = __('workflows.editor.connections_cannot_form_a_cycle');
        }

        return array_values(array_unique($errors));
    }

    /**
     * The names of the steps whose authentication is a delegated access
     * entry, so they act as the person who started the run.
     *
     * @return list<string>
     */
    public function stepsActingAsTheCaller(WorkflowGraph $graph): array
    {
        $names = [];

        foreach ($graph->nodes as $node) {
            if (! $this->registry->has($node->type)) {
                continue;
            }

            foreach ($this->registry->make($node->type)->inputs() as $field) {
                if ($field->type === Field::CREDENTIAL && DelegatedAccess::idFromReference($node->config[$field->name] ?? null) !== null) {
                    $names[] = $node->name;

                    break;
                }
            }
        }

        return $names;
    }
}
