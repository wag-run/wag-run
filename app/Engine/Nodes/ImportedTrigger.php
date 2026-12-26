<?php

namespace App\Engine\Nodes;

use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;
use App\Engine\EventTrigger;
use App\Engine\ImportedRequest;
use App\Engine\NewListItems;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Engine\PreviewableTrigger;
use App\Engine\TriggerTemplates;
use App\Enums\NodeKind;
use App\Models\ApiAction;
use App\Models\Workspace;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A GET action of an imported API that returns a list, as a trigger that
 * starts the workflow for each new item in it. Every few minutes it sends
 * the action's request, exactly as the action node would, finds
 * the list and each item's ID where the import says, and remembers the IDs
 * it has seen, so the first check only notes what is already there.
 *
 * Its fields are the action's parameters, and they are filled in before
 * a run exists, so their placeholders can read only the data store and
 * secrets. Only the first page of the list is read.
 */
class ImportedTrigger extends Node implements EventTrigger, PreviewableTrigger
{
    public function __construct(public readonly ApiAction $action) {}

    /**
     * The type every imported action's trigger shares as a class. A
     * node's own type is {@see ApiAction::triggerType()}.
     */
    public static function type(): string
    {
        return 'api.trigger';
    }

    public function label(): string
    {
        return __('imports.trigger.label', ['action' => $this->action->label]);
    }

    public function description(): string
    {
        return __('imports.trigger.description', ['action' => $this->action->label]);
    }

    public function kind(): NodeKind
    {
        return NodeKind::Trigger;
    }

    public function category(): string
    {
        return $this->action->import->name;
    }

    public function paletteGroup(): array
    {
        return [__('common.triggers'), $this->action->import->name];
    }

    public function icon(): string
    {
        return 'globe-alt';
    }

    public function inputs(): array
    {
        return [
            ...(new ImportedAction($this->action))->fields(withDelegatedAccess: false),
            new Field('newest_first', __('nodes.feed_trigger.newest_first'), Field::BOOLEAN, default: true, description: __('imports.trigger.newest_first_help')),
            new Field('poll_minutes', __('nodes.feed_trigger.check_every_minutes'), Field::NUMBER, default: EventTrigger::DEFAULT_POLL_MINUTES),
        ];
    }

    public function outputs(array $config = []): array
    {
        return [
            new Output('id', __('imports.trigger.id'), 'string', __('imports.trigger.id_help', ['field' => $this->settings()['id_path']])),
            new Output('item', __('nodes.feed_trigger.item'), 'object', __('nodes.feed_trigger.item_help'), $this->itemOutputs()),
        ];
    }

    /**
     * The fields of an item, from the response's schema as the action's
     * outputs describe it: the body's own fields when the answer is the
     * list, or those of the list it wraps.
     *
     * @return list<Output>
     */
    protected function itemOutputs(): array
    {
        $body = collect((new ImportedAction($this->action))->outputs())->firstWhere('name', 'body');
        $listPath = trim($this->settings()['list_path']);

        foreach ($listPath === '' ? [] : explode('.', $listPath) as $name) {
            $body = collect($body === null ? [] : $body->children)->firstWhere('name', $name);
        }

        return $body === null ? [] : $body->children;
    }

    public function describe(): array
    {
        return [...parent::describe(), 'type' => $this->action->triggerType()];
    }

    public function configProblems(array $config): array
    {
        $templated = array_map(fn (string $name) => $config[$name] ?? null, $this->templatedInputNames());

        return app(TriggerTemplates::class)->readsRunData($templated) ? [__('nodes.feed_trigger.only_store_and_secrets')] : [];
    }

    public function execute(NodeContext $context): NodeResult
    {
        return NodeResult::complete($context->triggerInput());
    }

    /**
     * The action's inputs whose placeholders are filled in, as the action
     * node's own fields mark them, so the trigger checks and sends exactly
     * what the action would.
     *
     * @return list<string>
     */
    protected function templatedInputNames(): array
    {
        $fields = array_filter((new ImportedAction($this->action))->fields(), fn (Field $field) => $field->templated);

        return array_values(array_map(fn (Field $field) => $field->name, $fields));
    }

    public function listensBy(array $config): string
    {
        return EventTrigger::POLL;
    }

    public function pollEvery(array $config): int
    {
        return max(1, (int) ($config['poll_minutes'] ?? EventTrigger::DEFAULT_POLL_MINUTES));
    }

    public function poll(array $config, Workspace $workspace, ?array $state): array
    {
        $list = app(NewListItems::class);
        [$answer, $source] = $this->fetch($config, $workspace);
        $found = $list->since($this->items($answer, $config)['items'], $state, $source);

        return [
            'events' => array_map(fn (array $item) => $this->event($item), $found['new']),
            'state' => $found['memory'],
        ];
    }

    public function preview(array $config, Workspace $workspace, int $limit = 3): array
    {
        ['items' => $items, 'total' => $total] = $this->items($this->fetch($config, $workspace)[0], $config);

        return [
            'total' => $total,
            'skipped' => $total - count($items),
            'events' => array_map(fn (array $item) => $this->event($item), array_slice(array_reverse($items), 0, $limit)),
            'warning' => app(NewListItems::class)->warning($total, count($items), $this->settings()['id_path']),
        ];
    }

    public function subscribe(array $config, Workspace $workspace, string $url, string $secret): array
    {
        throw new RuntimeException(__('nodes.feed_trigger.no_webhooks'));
    }

    public function unsubscribe(array $config, Workspace $workspace, array $subscription): void {}

    public function receive(array $config, Request $request, string $secret): ?array
    {
        return null;
    }

    /**
     * What a run receives for an item.
     *
     * @param  array{id: string, item: mixed}  $item
     * @return array{id: string, item: mixed}
     */
    protected function event(array $item): array
    {
        return ['id' => $item['id'], 'item' => $item['item']];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{items: list<array{id: string, item: mixed}>, total: int}
     *
     * @throws RuntimeException when there is no list where the import says
     */
    protected function items(mixed $answer, array $config): array
    {
        $settings = $this->settings();

        return app(NewListItems::class)->find($answer, $settings['list_path'], $settings['id_path'], (bool) ($config['newest_first'] ?? true));
    }

    /**
     * Send the action's request with the trigger's settings, their
     * placeholders filled in, and return the decoded answer and what stands
     * for the list it asked for: a hash of the address and query, so a
     * placeholder that now reads another value is noticed, without keeping
     * a secret it may hold. Headers, such as a token, don't count.
     *
     * @param  array<string, mixed>  $config
     * @return array{0: mixed, 1: string}
     *
     * @throws RuntimeException when the request can't be sent, the API answers with an error, or the answer isn't JSON
     */
    protected function fetch(array $config, Workspace $workspace): array
    {
        $templates = app(TriggerTemplates::class);
        $templated = $this->templatedInputNames();
        $values = [];

        foreach ($this->action->inputs as $input) {
            $value = $config[$input['name']] ?? null;
            $values[$input['name']] = is_string($value) && in_array($input['name'], $templated, true) ? $templates->render($value, $workspace) : $value;
        }

        $credentialId = $config['credential'] ?? null;
        $credential = $this->action->import->auth && is_string($credentialId) && Str::isUuid($credentialId)
            ? $workspace->credentials()->whereKey($credentialId)->first()
            : null;

        try {
            $response = app(ImportedRequest::class)->send($this->action, $workspace, fn (string $name) => $values[$name] ?? null, $credential);
        } catch (ConnectionException $e) {
            throw new RuntimeException(__('imports.connection_failed', ['message' => $e->getMessage()]), previous: $e);
        } catch (RequestException $e) {
            throw new RuntimeException($e->getPrevious()?->getMessage() ?? $e->getMessage(), previous: $e);
        }

        if ($response->status() >= 400) {
            throw new RuntimeException(__('imports.answered', ['status' => $response->status(), 'reason' => $response->reason()]));
        }

        $answer = json_decode($response->body(), true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException(__('imports.trigger.not_json'));
        }

        $addressed = collect($this->action->inputs)
            ->filter(fn (array $input) => in_array($input['in'], ['path', 'query'], true))
            ->mapWithKeys(fn (array $input) => [$input['name'] => $values[$input['name']] ?? null])
            ->all();

        return [$answer, hash('sha256', (string) json_encode([$this->action->import->base_url, $this->action->path, $addressed]))];
    }

    /**
     * Where the list is in the answer and which field identifies an item.
     *
     * @return array{list_path: string, id_path: string}
     */
    protected function settings(): array
    {
        return [
            'list_path' => (string) ($this->action->trigger['list_path'] ?? ''),
            'id_path' => (string) ($this->action->trigger['id_path'] ?? ''),
        ];
    }
}
