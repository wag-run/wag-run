<?php

namespace App\Http\Controllers\Workflows;

use App\Engine\Definitions\Field;
use App\Engine\Editor\DataPicker;
use App\Engine\Editor\FieldFacts;
use App\Engine\Graph\GraphNode;
use App\Engine\Graph\StoreReferenceValidator;
use App\Engine\Graph\VariableValidator;
use App\Engine\Graph\WorkflowGraph;
use App\Engine\Masking\MaskPath;
use App\Engine\Masking\MaskRules;
use App\Engine\Node;
use App\Engine\NodeRegistry;
use App\Engine\Nodes\Note;
use App\Engine\Nodes\Triggers\FormTrigger;
use App\Engine\Nodes\Triggers\McpServerTrigger;
use App\Engine\Nodes\Triggers\WebhookTrigger;
use App\Engine\PreviewableTrigger;
use App\Engine\Redactor;
use App\Enums\NodeKind;
use App\Enums\ValueType;
use App\Models\DelegatedAccess;
use App\Models\ExecutionStep;
use App\Models\Workflow;
use App\Models\WorkflowTrigger;
use App\Models\Workspace;
use App\Services\ManualRuns;
use App\Support\CronDescription;
use App\Support\TimeZones;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * The selected node's settings panel, shaped for the editor page: what the
 * Livewire editor's inspector and partials/workflow-field worked out in
 * Blade, such as which fields show, their options and help, and what was
 * masked in the last run, worked out here from what is in the panel.
 */
class InspectorProps
{
    /**
     * @var array{credentials: array<string, array{type: string, label: string}>, secrets: array<string, string>, storeEntries: array<string, array{type: ValueType, collection: bool, read_only: bool}>, workflows: array<string, string>, users: array<string, string>}|null
     */
    protected ?array $choices = null;

    protected WorkflowGraph $graph;

    public function __construct(protected Workflow $workflow, protected Workspace $workspace)
    {
        $this->graph = $workflow->draft();
    }

    /**
     * @param  array{node: string, nodeName: string, form: array<string, mixed>, retry: array<string, mixed>, retryEnabled: bool, errorPath: bool, waitForAll: bool}  $panel
     * @return array<string, mixed>
     */
    public function for(array $panel): array
    {
        $node = $this->graph->node($panel['node']);
        $definition = app(NodeRegistry::class)->has($node->type) ? app(NodeRegistry::class)->make($node->type) : null;
        $base = [
            'node' => $node->id,
            'nodeName' => $panel['nodeName'],
            'form' => (object) $panel['form'],
            'retry' => $panel['retry'],
            'retryEnabled' => $panel['retryEnabled'],
            'errorPath' => $panel['errorPath'],
            'waitForAll' => $panel['waitForAll'],
        ];

        if (! $definition) {
            return [...$base, 'kind' => 'unknown'];
        }

        if ($definition->kind() === NodeKind::Note) {
            return [
                ...$base,
                'kind' => 'note',
                'label' => $definition->label(),
                'description' => $definition->description(),
                'colors' => array_map(fn (string $color): array => [$color, __("nodes.note.{$color}")], Note::COLORS),
                'opacities' => array_map(fn (string $percent): array => [$percent, "{$percent}%"], Note::OPACITIES),
            ];
        }

        $form = $panel['form'];
        $values = [...$form, ...FieldFacts::for($definition, $form, $this->choices()['storeEntries'], $this->graph->variables)];
        $inputs = $definition->inputs();
        $fields = [];

        foreach ($inputs as $field) {
            if ($field->isVisible($values, $inputs)) {
                $fields[] = $this->field($field->withDescription($definition->fieldHelp($field, $values)), $form[$field->name] ?? null, $values, $inputs, $definition, $node);
            }
        }

        $tabs = array_values(array_filter([
            $fields !== [] ? 'settings' : null,
            $definition->kind() === NodeKind::Action ? 'behavior' : null,
            'outputs',
            $definition->outputs($node->config) !== [] ? 'masking' : null,
        ]));

        return [
            ...$base,
            'kind' => $definition->kind() === NodeKind::Trigger ? 'trigger' : 'action',
            'label' => $definition->label(),
            'heading' => $definition->labelFor($node->config),
            'description' => $definition->description(),
            'hasErrorPort' => $definition->hasErrorPort(),
            'canWaitForAll' => $definition->kind() === NodeKind::Action && ! $definition->joinsBranches(),
            'trigger' => $this->triggerUrl($definition, $node),
            'problems' => [
                ...(app(VariableValidator::class)->problems($this->graph, $node->id)[$node->id] ?? []),
                ...(app(StoreReferenceValidator::class)->problems($this->graph, $this->workspace, $node->id)[$node->id] ?? []),
            ],
            'tabs' => $tabs,
            'fields' => $fields,
            'canCheck' => $definition instanceof PreviewableTrigger,
            'checkFillsTestSample' => app(ManualRuns::class)->testTrigger($this->workflow)?->id === $node->id,
            'picker' => collect($fields)->contains(fn (array $field) => $field['pickable'] && ! $field['eachItem']) ? app(DataPicker::class)->optionsFor($this->graph, $node->id, $this->workspace) : [],
            'itemPicker' => collect($fields)->contains(fn (array $field) => $field['pickable'] && $field['eachItem']) ? app(DataPicker::class)->optionsForEachItem($this->graph, $node->id, $this->workspace) : [],
            'outputs' => array_map(fn ($output): array => ['name' => $output->name, 'type' => $output->type, 'label' => $output->label], $definition->outputs($node->config)),
            'masking' => in_array('masking', $tabs, true) ? [...$this->lastRunMasking($node, $definition), 'always' => $node->masking['always'] ?? [], 'never' => $node->masking['never'] ?? []] : null,
        ];
    }

    /**
     * Choices for credential, secret, workflow and user fields. Settings are
     * listed by description and stored by UUID.
     *
     * @return array{credentials: array<string, array{type: string, label: string}>, secrets: array<string, string>, storeEntries: array<string, array{type: ValueType, collection: bool, read_only: bool}>, workflows: array<string, string>, users: array<string, string>}
     */
    public function choices(): array
    {
        if ($this->choices !== null) {
            return $this->choices;
        }

        $credentials = $this->workspace->credentials()->orderBy('description')->get(['id', 'type', 'description']);
        $delegated = DelegatedAccess::availableTo($this->workspace);

        return $this->choices = [
            'credentials' => [
                ...$credentials->mapWithKeys(fn ($credential) => [$credential->id => ['type' => $credential->type, 'label' => $credential->description]])->all(),
                ...$delegated->mapWithKeys(fn ($entry) => [$entry->reference() => ['type' => DelegatedAccess::CREDENTIAL_TYPE, 'label' => $entry->label()]])->all(),
            ],
            'secrets' => $this->workspace->secrets()->orderBy('key')->pluck('key', 'key')->all(),
            'storeEntries' => FieldFacts::storeEntries($this->workspace),
            'workflows' => $this->workspace->workflows()->whereKeyNot($this->workflow->id)->orderBy('name')->pluck('name', 'id')->all(),
            'users' => $this->workspace->organization->users()->wherePivotNull('deactivated_at')->orderBy('name')->get(['users.id', 'name', 'email'])
                ->mapWithKeys(fn ($user) => [$user->id => "{$user->name} ({$user->email})"])->all(),
        ];
    }

    /**
     * One field as the panel draws it.
     *
     * @param  array<string, mixed>  $values
     * @param  list<Field>  $siblings
     * @return array<string, mixed>
     */
    protected function field(Field $field, mixed $value, array $values, array $siblings, Node $definition, GraphNode $node): array
    {
        $described = [
            'name' => $field->name,
            'type' => $field->type,
            'label' => $field->label,
            'description' => $field->description,
            'help' => $field->description ?? ($field->templated ? __('workflows.editor.use_placeholders_to_insert_data') : null),
            'pickable' => $field->takesPlaceholders(),
            'eachItem' => $field->eachItemOf !== null,
            'json' => $field->isJson($values),
        ];

        $choices = fn (): array => $this->choices();

        return [...$described, ...match ($field->type) {
            Field::SELECT => ['options' => self::pairs($field->optionsFor($values, $siblings))],
            Field::VARIABLE => ['options' => [
                ...array_map(fn ($variable): array => [$variable->name, $variable->name.' · '.($variable->valueType()?->label() ?? $variable->type)], array_values($this->graph->variables)),
                ...(filled($value) && ! isset($this->graph->variables[$value]) ? [[(string) $value, __('workflows.editor.missing_variable', ['name' => $value])]] : []),
            ]],
            Field::STORE_ENTRY => ['options' => [
                ...array_map(fn (string $key, array $entry): array => [(string) $key, $key.' · '.$entry['type']->label().($entry['collection'] ? ' · '.__('workspaces.data_store.collection') : '')], array_keys($choices()['storeEntries']), $choices()['storeEntries']),
                ...(filled($value) && ! isset($choices()['storeEntries'][$value]) ? [[(string) $value, __('workflows.editor.missing_entry', ['key' => $value])]] : []),
            ]],
            Field::CREDENTIAL, Field::SECRET, Field::WORKFLOW, Field::USER => $this->choiceField($field),
            Field::CRON => ['cron' => $this->cron(trim((string) $value), trim((string) ($values['timezone'] ?? '')) ?: 'UTC')],
            Field::TIMEZONE => ['timezones' => [
                ...(trim((string) $value) !== '' && ! TimeZones::isKnown(trim((string) $value)) ? [['label' => null, 'zones' => [[trim((string) $value), __('workflows.editor.unknown_time_zone_option', ['timezone' => trim((string) $value)])]]]] : []),
                ['label' => null, 'zones' => [['UTC', 'UTC']]],
                ...array_map(fn (string $region, array $zones): array => ['label' => $region, 'zones' => self::pairs($zones)], array_keys(TimeZones::grouped()), TimeZones::grouped()),
            ]],
            Field::USERS => ['options' => self::pairs($choices()['users'])],
            Field::LIST, Field::SCHEMA => $this->listField($field, $value, $definition),
            default => [],
        }];
    }

    /**
     * A credential, secret, workflow or user field: its options, and for an
     * account field, how a new account can be connected from here.
     *
     * @return array<string, mixed>
     */
    protected function choiceField(Field $field): array
    {
        $options = match ($field->type) {
            Field::CREDENTIAL => collect($this->choices()['credentials'])
                ->filter(fn (array $credential) => $field->credentialTypes === [] || in_array($credential['type'], $field->credentialTypes, true))
                ->map(fn (array $credential) => $credential['label'])->all(),
            Field::SECRET => $this->choices()['secrets'],
            Field::WORKFLOW => $this->choices()['workflows'],
            Field::USER => $this->choices()['users'],
            default => [],
        };

        // Accounts connect from the node only through the install's app. Without one, say what to set
        // only when the field has no other way in: no other type, and no app of its own on a credential.
        $oauthType = $field->type === Field::CREDENTIAL ? $field->connectableOAuthType() : null;
        $otherWaysIn = count($field->credentialTypes) > 1 || $oauthType?->fields() !== [];

        if ($oauthType && ! $oauthType->isConfigured() && $otherWaysIn) {
            $oauthType = null;
        }

        $canConnect = Auth::user()->can('edit-workflows', $this->workspace) && Auth::user()->can('manage-credentials', $this->workspace);

        $account = match (true) {
            $oauthType && ! $oauthType->isConfigured() => ['state' => 'not_set_up', 'text' => __('workflows.editor.provider_not_set_up', ['provider' => $oauthType->label(), 'keys' => implode(' and ', $oauthType->environmentKeys())])],
            $oauthType && $canConnect => ['state' => 'connect', 'text' => $options === [] ? __('workflows.editor.connect_provider', ['provider' => $oauthType->label()]) : __('workflows.editor.connect_another_provider_account', ['provider' => $oauthType->label()])],
            $oauthType && $options === [] => ['state' => 'ask_admin', 'text' => __('workflows.editor.ask_an_admin_to_connect', ['provider' => $oauthType->label()])],
            $options === [] && $field->type === Field::CREDENTIAL => ['state' => 'add_first', 'text' => __('workflows.editor.add_one_under_credentials_first')],
            default => null,
        };

        return ['options' => self::pairs($options), 'account' => $account];
    }

    /**
     * What a cron expression means and when it next runs.
     *
     * @return array{expression: string, valid: bool, description: ?string, timezone: string, knownTimezone: bool, nextRuns: list<string>}
     */
    protected function cron(string $expression, string $timezone): array
    {
        $valid = $expression !== '' && CronDescription::isValid($expression);

        return [
            'expression' => $expression,
            'valid' => $valid,
            'description' => $valid ? CronDescription::describe($expression) : null,
            'timezone' => $timezone,
            'knownTimezone' => TimeZones::isKnown($timezone),
            'nextRuns' => $valid && TimeZones::isKnown($timezone)
                ? array_map(fn (CarbonImmutable $run): string => $run->isoFormat('ddd D MMM YYYY, HH:mm'), CronDescription::nextRuns($expression, $timezone))
                : [],
        ];
    }

    /**
     * A list of rows: its sub-fields, and for each row the ones that show,
     * and the title and summary a folded row shows.
     *
     * @return array<string, mixed>
     */
    protected function listField(Field $field, mixed $value, Node $definition): array
    {
        $sub = fn (Field $nested): array => [
            'name' => $nested->name,
            'type' => $nested->type,
            'label' => $nested->label,
            'description' => $nested->description,
            'options' => self::pairs($nested->options),
            'addLabel' => $nested->addLabel,
            'fields' => array_map(fn (Field $inner): array => ['name' => $inner->name, 'type' => $inner->type, 'label' => $inner->label, 'options' => self::pairs($inner->options)], $nested->fields),
        ];
        $rows = [];

        foreach ((array) $value as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $title = $row[$field->fields[0]->name ?? ''] ?? null;
            $rows[] = [
                'index' => $index,
                'title' => filled($title) && is_scalar($title) ? (string) $title : __('workflows.editor.untitled'),
                'summary' => $field->foldRows ? $definition->rowSummary($field->name, $row) : '',
                'visible' => array_values(array_map(fn (Field $nested) => $nested->name, array_filter($field->fields, fn (Field $nested) => $nested->isVisible($row, $field->fields)))),
            ];
        }

        return [
            'foldRows' => $field->foldRows,
            'addLabel' => $field->addLabel,
            'fields' => array_map($sub, $field->fields),
            'rows' => $rows,
        ];
    }

    /**
     * Where the published trigger behind the node listens, or how its
     * events are arriving.
     *
     * @return array<string, mixed>|null
     */
    protected function triggerUrl(Node $definition, GraphNode $node): ?array
    {
        $published = $definition->kind() === NodeKind::Trigger ? $this->workflow->triggers()->where('node_id', $node->id)->first() : null;

        if ($definition instanceof McpServerTrigger) {
            if (! config('services.mcp_server_enabled')) {
                return ['kind' => 'mcp_off'];
            }

            if ($published?->type === WorkflowTrigger::MCP && $published->url()) {
                $serverName = (string) ($published->config()['server_name'] ?? 'workflow');

                return [
                    'kind' => 'mcp',
                    'url' => $published->url(),
                    'serverName' => $serverName,
                    'command' => "claude mcp add --transport http {$serverName} {$published->url()}",
                    'config' => (string) json_encode(['mcpServers' => [$serverName => ['type' => 'http', 'url' => $published->url()]]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
                ];
            }

            return ['kind' => 'pending'];
        }

        if ($definition instanceof WebhookTrigger || $definition instanceof FormTrigger) {
            return $published && in_array($published->type, [WorkflowTrigger::WEBHOOK, WorkflowTrigger::FORM], true)
                ? ['kind' => 'url', 'url' => $published->url(), 'label' => $published->type === WorkflowTrigger::FORM ? __('workflows.edit.form_url') : __('common.webhook_url')]
                : ['kind' => 'pending'];
        }

        if ($published && in_array($published->type, [WorkflowTrigger::POLL, WorkflowTrigger::SUBSCRIPTION], true)) {
            return ['kind' => 'event', 'error' => filled($published->state['error'] ?? null), 'text' => match (true) {
                filled($published->state['error'] ?? null) => __('workflows.edit.event_trigger_error', ['message' => $published->state['error']]),
                $published->type === WorkflowTrigger::SUBSCRIPTION => isset($published->state['subscription']) ? __('workflows.edit.webhook_registered') : __('workflows.edit.webhook_not_registered_yet'),
                filled($published->state['checked_at'] ?? null) => __('workflows.edit.last_checked', ['ago' => Carbon::parse($published->state['checked_at'])->diffForHumans()]),
                default => __('workflows.edit.first_check_soon'),
            }];
        }

        return null;
    }

    /**
     * What was masked in the node's output (a trigger's: the run's trigger
     * data) the last time it ran, one row per path with list positions
     * written as [*], and how many of them are masked. A row "Don't mask"
     * can let through says so in can_unmask: not one in "Always mask", nor
     * one holding a secret the run knew.
     *
     * @return array{ran: bool, rows: list<array{path: string, reason: string, can_unmask: bool, never: bool}>, count: int}
     */
    public function lastRunMasking(GraphNode $node, Node $definition): array
    {
        $none = ['ran' => false, 'rows' => [], 'count' => 0];

        if ($definition->kind() === NodeKind::Trigger) {
            $execution = $this->workflow->executions()->where('trigger_node_id', $node->id)->latest()->latest('id')->first();
            [$ran, $data] = [$execution !== null, $execution?->input];
        } else {
            $step = ExecutionStep::query()
                ->whereIn('execution_id', $this->workflow->executions()->select('id'))
                ->where('node_id', $node->id)
                ->whereNotNull('output')
                ->latest('id')
                ->first();
            [$ran, $data, $execution] = [$step !== null, $step?->output, $step?->execution];
        }

        if (! $ran) {
            return $none;
        }

        $ranGraph = $execution->version->toGraph();
        $ranWith = MaskRules::for($ranGraph->has($node->id) ? $ranGraph->node($node->id) : null);
        $rows = [];

        foreach (Redactor::forShowing($this->workspace, $execution)->explain($data, MaskRules::for($node), $ranWith) as $explained) {
            $path = MaskPath::wildcard($explained['path']);
            $reason = match ($explained['reason']) {
                'header' => __('workflows.edit.masking.reason_header', ['name' => $explained['detail']]),
                'field' => __('workflows.edit.masking.reason_field', ['name' => $explained['detail']]),
                'organization' => __('workflows.edit.masking.reason_organization', ['name' => $explained['detail']]),
                'always' => __('workflows.edit.masking.reason_always'),
                'known' => __('workflows.edit.masking.reason_known'),
                default => __('workflows.edit.masking.reason_value'),
            };
            $rows[$path] ??= [
                'path' => $path,
                'reason' => $explained['in_json'] ? __('workflows.edit.masking.reason_in_json', ['reason' => $reason]) : $reason,
                'can_unmask' => ! in_array($explained['reason'], ['always', 'known'], true),
                'never' => $explained['never'],
            ];
        }

        $rows = array_values($rows);

        return ['ran' => true, 'rows' => $rows, 'count' => count(array_filter($rows, fn (array $row) => ! $row['never']))];
    }

    /**
     * Options as [value, label] pairs, which keep their order in JSON.
     *
     * @param  array<int|string, string>  $options
     * @return list<array{0: string, 1: string}>
     */
    public static function pairs(array $options): array
    {
        return array_map(fn ($value, $label): array => [(string) $value, (string) $label], array_keys($options), array_values($options));
    }
}
