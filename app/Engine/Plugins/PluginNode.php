<?php

namespace App\Engine\Plugins;

use App\Engine\Definitions\Field;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Engine\Resumption;
use App\Enums\NodeKind;
use App\Enums\ResumeReason;
use App\Models\Workspace;
use Illuminate\Support\Carbon;
use stdClass;
use Throwable;

/**
 * One of a plugin's actions, as a node. Like an imported API action, every
 * plugin node is this class, built from the plugin's manifest: its type,
 * label, fields, and outputs come from there, and its work is done by the
 * plugin's execute(ctx) in a sandbox ({@see PluginHost}).
 */
class PluginNode extends Node
{
    /**
     * @param  array<string, mixed>  $definition  the manifest's entry for this node
     */
    public function __construct(public readonly InstalledPlugin $plugin, public readonly array $definition) {}

    /**
     * The type every plugin node shares as a class. A node's own type is
     * {@see nodeType()}.
     */
    public static function type(): string
    {
        return 'plugin.node';
    }

    public function nodeType(): string
    {
        return $this->plugin->manifest->type($this->definition['key']);
    }

    public function key(): string
    {
        return $this->definition['key'];
    }

    public function label(): string
    {
        return $this->definition['label'];
    }

    public function description(): string
    {
        return (string) ($this->definition['description'] ?? '');
    }

    public function kind(): NodeKind
    {
        return NodeKind::Action;
    }

    public function category(): string
    {
        return (string) ($this->definition['category'] ?? null ?: $this->plugin->manifest->label());
    }

    /**
     * The plugin's Heroicon, if the editor has it.
     */
    public function icon(): string
    {
        $icon = (string) ($this->definition['icon'] ?? '');
        $known = preg_match('/^[a-z0-9-]+$/', $icon) === 1 && (
            is_file(resource_path("views/flux/icon/{$icon}.blade.php"))
            || is_file(base_path("vendor/livewire/flux/stubs/resources/views/flux/icon/{$icon}.blade.php"))
        );

        return $known ? $icon : 'puzzle-piece';
    }

    public function inputs(): array
    {
        return $this->plugin->manifest->fields(array_values((array) ($this->definition['inputs'] ?? [])));
    }

    public function outputs(array $config = []): array
    {
        return $this->plugin->manifest->outputs(array_values((array) ($this->definition['outputs'] ?? [])));
    }

    public function timeout(): int
    {
        return $this->stepTimeout() + 30;
    }

    /**
     * Seconds the plugin's code may run: what the node asks for, within
     * this install's limit.
     */
    public function stepTimeout(): int
    {
        $limit = max(1, (int) config('workflows.plugins.timeout'));
        $asked = (int) ($this->definition['timeout'] ?? 0);

        return $asked > 0 ? min($asked, $limit) : $limit;
    }

    public function describe(): array
    {
        return [...parent::describe(), 'type' => $this->nodeType()];
    }

    public function execute(NodeContext $context): NodeResult
    {
        return $this->run($context, null);
    }

    /**
     * A plugin step that waited runs again from scratch, with what it saved
     * and why it is running again.
     */
    public function resume(NodeContext $context, Resumption $resumption): NodeResult
    {
        return match ($resumption->reason) {
            ResumeReason::TimerElapsed => $this->run($context, ['reason' => 'timer', 'payload' => null]),
            ResumeReason::External => $this->run($context, ['reason' => 'response', 'payload' => $resumption->payload]),
            default => parent::resume($context, $resumption),
        };
    }

    /**
     * @param  array{reason: string, payload: mixed}|null  $resumption
     */
    protected function run(NodeContext $context, ?array $resumption): NodeResult
    {
        $inputs = $context->inputs();

        try {
            $answer = app(PluginHost::class)->invoke(
                $this->plugin,
                'node',
                $this->key(),
                'execute',
                [
                    'inputs' => $this->forPlugin($inputs),
                    'state' => $context->state()['plugin_state'] ?? null,
                    'resumption' => $resumption,
                    'step' => ['attempt' => (int) $context->step->attempt],
                ],
                $this->http($context->workspace(), $inputs)->answer(...),
                ['timeout_ms' => $this->stepTimeout() * 1000],
            );
        } catch (PluginFailure $e) {
            return NodeResult::fail($e->getMessage(), retryable: $e->retryable());
        }

        return $this->result($answer['value']);
    }

    /**
     * @param  array<string, mixed>  $inputs
     */
    protected function http(Workspace $workspace, array $inputs): PluginHttp
    {
        $credentialIds = [];

        foreach ($this->inputs() as $field) {
            if ($field->type === Field::CREDENTIAL && is_string($inputs[$field->name] ?? null)) {
                $credentialIds[] = $inputs[$field->name];
            }
        }

        return new PluginHttp($this->plugin, $workspace, $credentialIds);
    }

    /**
     * The inputs as JSON should carry them: PHP's empty array is a list, so
     * a key-value field with no rows is sent as an empty object.
     *
     * @param  array<string, mixed>  $inputs
     */
    protected function forPlugin(array $inputs): stdClass
    {
        foreach ($this->inputs() as $field) {
            if ($field->type === Field::KEY_VALUE && ($inputs[$field->name] ?? null) === []) {
                $inputs[$field->name] = new stdClass;
            }
        }

        return (object) $inputs;
    }

    /**
     * What the plugin returned, as a result the engine understands. A value
     * that isn't one of ctx's results completes the step with it.
     */
    protected function result(mixed $value): NodeResult
    {
        if (! is_array($value) || ($value['$wag'] ?? null) !== 'result') {
            return NodeResult::complete($value);
        }

        return match ($value['kind'] ?? null) {
            'complete' => ($value['port'] ?? 'main') === 'main'
                ? NodeResult::complete($value['output'] ?? null)
                : NodeResult::fail(__('plugins.errors.unknown_port', ['port' => (string) $value['port']]), retryable: false),
            'fail' => NodeResult::fail((string) ($value['message'] ?? ''), retryable: (bool) ($value['retryable'] ?? true), output: $value['output'] ?? null),
            'wait' => $this->wait($value),
            default => NodeResult::fail(__('plugins.errors.unknown_result'), retryable: false),
        };
    }

    /**
     * @param  array<string, mixed>  $value
     */
    protected function wait(array $value): NodeResult
    {
        $state = ['plugin_state' => $value['state'] ?? null];

        try {
            if ($value['forResponse'] ?? false) {
                return NodeResult::waitForResponse(isset($value['timeout']) ? Carbon::parse($value['timeout']) : null, $state);
            }

            return NodeResult::waitUntil(Carbon::parse((string) $value['until']), $state);
        } catch (Throwable) {
            return NodeResult::fail(__('plugins.errors.bad_wait'), retryable: false);
        }
    }
}
