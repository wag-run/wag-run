<?php

namespace App\Engine\Nodes\Triggers;

use App\Credentials\HttpAuthenticator;
use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;
use App\Engine\EventTrigger;
use App\Engine\NewListItems;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Engine\PreviewableTrigger;
use App\Engine\TriggerTemplates;
use App\Enums\NodeKind;
use App\Models\Credential;
use App\Models\Workspace;
use App\Support\FeedReader;
use App\Support\Redirects;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Starts the workflow for each new item in an RSS or Atom feed, or in a list
 * a JSON API returns, for sources that send no webhooks. Every few minutes
 * it fetches the address and remembers the IDs it has seen, so the first
 * check only notes what is already there, and so does the first check of
 * another address, as when a placeholder in it now reads another value.
 *
 * Its fields are filled in before a run exists, so their placeholders can
 * read only the data store and secrets. Redirects are followed one hop at a
 * time, and only hops on the address's own host get the authentication and
 * headers.
 */
class FeedTrigger extends Node implements EventTrigger, PreviewableTrigger
{
    /**
     * The largest answer it reads.
     */
    public const MAX_BYTES = 5_242_880;

    /**
     * Why the last fetch stopped reading the answer, if it did. The HTTP
     * client reports any error in a download's progress as a failed
     * connection, so the reason is kept here to report instead.
     */
    protected ?string $stoppedBecause = null;

    public static function type(): string
    {
        return 'core.feed_trigger';
    }

    public function label(): string
    {
        return __('nodes.feed_trigger.label');
    }

    public function description(): string
    {
        return __('nodes.feed_trigger.description');
    }

    public function kind(): NodeKind
    {
        return NodeKind::Trigger;
    }

    public function icon(): string
    {
        return 'rss';
    }

    public function inputs(): array
    {
        return [
            new Field('url', __('nodes.http_request.url'), Field::TEXT, required: true, templated: true, description: __('nodes.feed_trigger.url_help')),
            new Field('format', __('nodes.feed_trigger.format'), Field::SELECT, required: true, default: 'feed', options: [
                'feed' => __('nodes.feed_trigger.rss_or_atom'),
                'json' => __('nodes.feed_trigger.json_list'),
            ]),
            new Field('credential', __('common.authentication'), Field::CREDENTIAL, credentialTypes: ['http_basic', 'api_token']),
            new Field('headers', __('common.headers'), Field::KEY_VALUE, templated: true),
            new Field('list_path', __('nodes.feed_trigger.list'), Field::TEXT, description: __('nodes.feed_trigger.list_help'), visibleWhen: ['format' => 'json']),
            new Field('id_path', __('nodes.feed_trigger.item_id'), Field::TEXT, required: true, default: 'id', description: __('nodes.feed_trigger.item_id_help'), visibleWhen: ['format' => 'json']),
            new Field('newest_first', __('nodes.feed_trigger.newest_first'), Field::BOOLEAN, default: true, description: __('nodes.feed_trigger.newest_first_help'), visibleWhen: ['format' => 'json']),
            new Field('poll_minutes', __('nodes.feed_trigger.check_every_minutes'), Field::NUMBER, default: EventTrigger::DEFAULT_POLL_MINUTES),
        ];
    }

    public function outputs(array $config = []): array
    {
        if ($this->isJson($config)) {
            return [
                new Output('id', __('nodes.feed_trigger.id'), 'string', __('nodes.feed_trigger.id_help')),
                new Output('item', __('nodes.feed_trigger.item'), 'object', __('nodes.feed_trigger.item_help')),
            ];
        }

        return [
            new Output('id', __('nodes.feed_trigger.id'), 'string', __('nodes.feed_trigger.entry_id_help')),
            new Output('title', __('common.title'), 'string'),
            new Output('link', __('nodes.feed_trigger.link'), 'string'),
            new Output('summary', __('nodes.feed_trigger.summary'), 'string', __('nodes.feed_trigger.summary_help')),
            new Output('author', __('nodes.feed_trigger.author'), 'string'),
            new Output('published_at', __('nodes.feed_trigger.published_at'), 'string', __('nodes.feed_trigger.published_at_help')),
        ];
    }

    public function configProblems(array $config): array
    {
        $templated = [$config['url'] ?? null, ...array_values((array) ($config['headers'] ?? []))];

        return app(TriggerTemplates::class)->readsRunData($templated) ? [__('nodes.feed_trigger.only_store_and_secrets')] : [];
    }

    public function execute(NodeContext $context): NodeResult
    {
        return NodeResult::complete($context->triggerInput());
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
        [$body, $source] = $this->fetch($config, $workspace);
        $found = app(NewListItems::class)->since($this->items($body, $config)['items'], $state, $source);

        return [
            'events' => array_column($found['new'], 'item'),
            'state' => $found['memory'],
        ];
    }

    public function preview(array $config, Workspace $workspace, int $limit = 3): array
    {
        ['items' => $items, 'total' => $total] = $this->items($this->fetch($config, $workspace)[0], $config);

        return [
            'total' => $total,
            'skipped' => $total - count($items),
            'events' => array_column(array_slice(array_reverse($items), 0, $limit), 'item'),
            'warning' => $this->warning($config, $total, count($items)),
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
     * @param  array<string, mixed>  $config
     */
    protected function isJson(array $config): bool
    {
        return ($config['format'] ?? 'feed') === 'json';
    }

    /**
     * The items in the answer, oldest first, each with its ID and what a
     * run receives for it, and how many the answer lists, counting those
     * without an ID, which are skipped.
     *
     * @param  array<string, mixed>  $config
     * @return array{items: list<array{id: string, item: array<string, mixed>}>, total: int}
     *
     * @throws RuntimeException when the answer isn't what the format says
     */
    protected function items(string $body, array $config): array
    {
        if (! $this->isJson($config)) {
            ['entries' => $entries, 'total' => $total] = app(FeedReader::class)->read($body);

            return [
                'items' => array_map(fn (array $entry) => ['id' => $entry['id'], 'item' => $entry], array_reverse($entries)),
                'total' => $total,
            ];
        }

        $answer = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException(__('nodes.feed_trigger.not_json'));
        }

        $found = app(NewListItems::class)->find($answer, (string) ($config['list_path'] ?? ''), (string) ($config['id_path'] ?? ''), (bool) ($config['newest_first'] ?? true));

        return [
            'items' => array_map(fn (array $item) => ['id' => $item['id'], 'item' => $item], $found['items']),
            'total' => $found['total'],
        ];
    }

    /**
     * What Check now should point out about what a check found, if anything.
     *
     * @param  array<string, mixed>  $config
     */
    protected function warning(array $config, int $total, int $kept): ?string
    {
        $path = trim((string) ($config['id_path'] ?? ''));
        $skipped = $total - $kept;

        if ($total === 0) {
            return __('nodes.feed_trigger.nothing_listed');
        }

        if ($kept === 0) {
            return $this->isJson($config)
                ? __('nodes.feed_trigger.no_item_has_an_id', ['total' => $total, 'path' => $path])
                : __('nodes.feed_trigger.no_entry_has_an_id', ['total' => $total]);
        }

        if ($skipped > 0) {
            return $this->isJson($config)
                ? trans_choice('nodes.feed_trigger.some_items_skipped', $skipped, ['skipped' => $skipped, 'total' => $total, 'path' => $path])
                : trans_choice('nodes.feed_trigger.some_entries_skipped', $skipped, ['skipped' => $skipped, 'total' => $total]);
        }

        return null;
    }

    /**
     * Fetch the address with its placeholders filled in, and return the
     * answer's body and what stands for the address: a hash of it, so a
     * placeholder that now reads another value is noticed without keeping
     * a secret the address may hold. Headers, such as a token, don't count.
     *
     * @param  array<string, mixed>  $config
     * @return array{0: string, 1: string}
     *
     * @throws RuntimeException when the address isn't allowed, can't be reached, answers with an error, or is too large
     */
    protected function fetch(array $config, Workspace $workspace): array
    {
        $templates = app(TriggerTemplates::class);
        $url = trim($this->text($templates->render((string) ($config['url'] ?? ''), $workspace)));
        $headers = [];

        foreach ((array) ($config['headers'] ?? []) as $name => $value) {
            if ($name !== '') {
                $headers[$name] = $this->text($templates->render((string) $value, $workspace));
            }
        }

        if ($url === '') {
            throw new RuntimeException(__('nodes.feed_trigger.no_address'));
        }

        $credential = $this->credential($workspace, $config['credential'] ?? null);
        $json = $this->isJson($config);
        $this->stoppedBecause = null;

        try {
            [$response] = Redirects::follow(
                fn (string $host, bool $trusted) => $this->request($workspace, $json, $trusted ? $headers : [], $trusted ? $credential : null),
                'GET',
                $url,
            );
        } catch (ConnectionException $e) {
            throw new RuntimeException($this->stoppedBecause ?? __('nodes.http_request.connection_failed_message', ['message' => $e->getMessage()]), previous: $e);
        }

        if (! $response->successful()) {
            throw new RuntimeException(__('nodes.feed_trigger.answered', ['status' => $response->status(), 'reason' => $response->reason()]));
        }

        return [$response->body(), hash('sha256', $url)];
    }

    /**
     * One hop's request, with the authentication and headers when it may
     * have them, refusing an answer over {@see MAX_BYTES}.
     *
     * @param  array<string, string>  $headers
     *
     * @throws RuntimeException when the credential can't be used for HTTP
     */
    protected function request(Workspace $workspace, bool $json, array $headers, ?Credential $credential): PendingRequest
    {
        $limit = self::MAX_BYTES;
        $stop = fn (string $reason) => $this->stoppedBecause = $reason;

        $request = Http::guarded($workspace)
            ->timeout(30)
            ->accept($json ? 'application/json' : 'application/rss+xml, application/atom+xml, application/xml;q=0.9, text/xml;q=0.9, */*;q=0.8')
            ->withOptions(['progress' => function (int $expected, int $received) use ($limit, $stop) {
                if ($expected > $limit || $received > $limit) {
                    throw new RuntimeException($stop(__('nodes.feed_trigger.too_large', ['limit' => round($limit / 1048576).' MB'])));
                }
            }])
            ->withHeaders($headers);

        if ($credential === null) {
            return $request;
        }

        $type = $credential->credentialType();

        if (! $type instanceof HttpAuthenticator) {
            throw new RuntimeException(__('nodes.http_request.credential_cannot_be_used_for_http', ['name' => $credential->description]));
        }

        return $type->authenticate($request, $credential->config);
    }

    /**
     * @throws RuntimeException when a credential is chosen but isn't in the workspace
     */
    protected function credential(Workspace $workspace, mixed $id): ?Credential
    {
        if ($id === null || $id === '') {
            return null;
        }

        $credential = is_string($id) && Str::isUuid($id) ? $workspace->credentials()->whereKey($id)->first() : null;

        return $credential ?? throw new RuntimeException(__('nodes.feed_trigger.credential_not_found'));
    }

    /**
     * A rendered placeholder as text: a value the data store holds as a
     * number or a flag becomes its text, and anything else becomes empty.
     */
    protected function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
