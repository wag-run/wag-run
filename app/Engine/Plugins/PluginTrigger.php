<?php

namespace App\Engine\Plugins;

use App\Engine\Definitions\Field;
use App\Engine\EventTrigger;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Engine\TriggerTemplates;
use App\Enums\NodeKind;
use App\Models\Workspace;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * One of a plugin's triggers. A polling trigger's poll(ctx, cursor) runs in
 * the sandbox on the trigger's schedule and returns new items, each of which
 * starts a run, and the cursor to pass next time.
 *
 * Webhook triggers (subscribe, unsubscribe, receive) are part of the
 * contract but not of this prototype.
 */
class PluginTrigger extends PluginNode implements EventTrigger
{
    public static function type(): string
    {
        return 'plugin.trigger';
    }

    public function kind(): NodeKind
    {
        return NodeKind::Trigger;
    }

    public function category(): string
    {
        return __('common.triggers');
    }

    public function paletteGroup(): array
    {
        return [$this->category(), (string) ($this->definition['category'] ?? null ?: $this->plugin->manifest->label())];
    }

    public function configProblems(array $config): array
    {
        $problems = $this->listensBy($config) === EventTrigger::WEBHOOK ? [__('plugins.errors.webhooks_not_yet')] : [];
        $templated = array_intersect_key($config, array_flip(array_map(fn (Field $field) => $field->name, array_filter($this->inputs(), fn (Field $field) => $field->templated))));

        return app(TriggerTemplates::class)->readsRunData($templated) ? [...$problems, __('imports.trigger.only_store_and_secrets')] : $problems;
    }

    public function execute(NodeContext $context): NodeResult
    {
        return NodeResult::complete($context->triggerInput());
    }

    public function listensBy(array $config): string
    {
        return ($this->definition['listens_by'] ?? 'poll') === 'webhook' ? EventTrigger::WEBHOOK : EventTrigger::POLL;
    }

    /**
     * Minutes between checks, as the scheduler counts them.
     */
    public function pollEvery(array $config): int
    {
        return max(1, (int) ceil(((int) ($this->definition['poll_every'] ?? 300)) / 60));
    }

    public function poll(array $config, Workspace $workspace, ?array $state): array
    {
        $inputs = $this->inputsFor($config, $workspace);

        try {
            $answer = app(PluginHost::class)->invoke(
                $this->plugin,
                'trigger',
                $this->key(),
                'poll',
                ['inputs' => $this->forPlugin($inputs), 'cursor' => $state['cursor'] ?? null],
                $this->http($workspace, $inputs)->answer(...),
                ['timeout_ms' => $this->stepTimeout() * 1000],
            );
        } catch (PluginFailure $e) {
            throw new RuntimeException($e->getMessage(), previous: $e);
        }

        $value = $answer['value'];

        if (! is_array($value) || ! is_array($value['items'] ?? null) || ! array_is_list($value['items'])) {
            throw new RuntimeException(__('plugins.errors.bad_poll'));
        }

        return [
            'events' => array_map(fn (mixed $item) => is_array($item) ? $item : ['value' => $item], $value['items']),
            'state' => ['cursor' => $value['cursor'] ?? null],
        ];
    }

    public function subscribe(array $config, Workspace $workspace, string $url, string $secret): array
    {
        throw new RuntimeException(__('plugins.errors.webhooks_not_yet'));
    }

    public function unsubscribe(array $config, Workspace $workspace, array $subscription): void {}

    public function receive(array $config, Request $request, string $secret): ?array
    {
        return null;
    }

    /**
     * The trigger's settings with their defaults, and templated ones
     * rendered against the workspace's store and secrets.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    protected function inputsFor(array $config, Workspace $workspace): array
    {
        $templates = app(TriggerTemplates::class);
        $inputs = [];

        foreach ($this->inputs() as $field) {
            $value = $config[$field->name] ?? $field->default;
            $inputs[$field->name] = $field->templated && is_string($value) && str_contains($value, '{{') ? $templates->render($value, $workspace) : $value;
        }

        return $inputs;
    }
}
