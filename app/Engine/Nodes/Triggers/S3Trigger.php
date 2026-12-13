<?php

namespace App\Engine\Nodes\Triggers;

use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;
use App\Engine\EventTrigger;
use App\Engine\NewListItems;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Engine\Nodes\Actions\S3Node;
use App\Engine\PreviewableTrigger;
use App\Enums\NodeKind;
use App\Models\Credential;
use App\Models\Workspace;
use App\Services\ObjectStorage;
use Aws\Exception\AwsException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Starts the workflow for each new file in an S3 or S3-compatible bucket,
 * optionally only under a prefix. Every few minutes it lists the bucket and
 * remembers the files it has seen, so the first check only notes what is
 * already there. A file uploaded again at the same key counts as new.
 */
class S3Trigger extends Node implements EventTrigger, PreviewableTrigger
{
    /**
     * The most files a check reads. Past it the check fails, since files it
     * could not read would never start a run.
     */
    public const MAX_FILES = 5000;

    public function __construct(protected ObjectStorage $storage) {}

    public static function type(): string
    {
        return 'core.s3_trigger';
    }

    public function label(): string
    {
        return __('nodes.s3_trigger.label');
    }

    public function description(): string
    {
        return __('nodes.s3_trigger.description');
    }

    public function kind(): NodeKind
    {
        return NodeKind::Trigger;
    }

    public function icon(): string
    {
        return 'cloud';
    }

    public function inputs(): array
    {
        return [
            new Field('credential', __('nodes.s3_upload.storage'), Field::CREDENTIAL, required: true, credentialTypes: ['s3'], description: __('nodes.s3_upload.add_one_under_credentials')),
            new Field('bucket', __('nodes.s3_upload.bucket'), Field::TEXT, required: true, description: __('nodes.s3_list.bucket_help')),
            new Field('prefix', __('nodes.s3_list.prefix'), Field::TEXT, description: __('nodes.s3_trigger.prefix_help')),
            new Field('poll_minutes', __('nodes.feed_trigger.check_every_minutes'), Field::NUMBER, default: EventTrigger::DEFAULT_POLL_MINUTES),
        ];
    }

    public function outputs(array $config = []): array
    {
        return [
            new Output('bucket', __('nodes.s3_upload.bucket'), 'string'),
            new Output('key', __('nodes.s3_upload.key'), 'string', __('nodes.s3_trigger.key_help')),
            new Output('name', __('nodes.s3_trigger.name'), 'string', __('nodes.s3_trigger.name_help')),
            new Output('size', __('nodes.s3_upload.size_in_bytes'), 'number'),
            new Output('last_modified', __('nodes.s3_trigger.last_modified'), 'string', __('nodes.s3_trigger.last_modified_help')),
        ];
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
        [$items, $source] = $this->files($config, $workspace);
        $found = app(NewListItems::class)->since($items, $state, $source);

        return [
            'events' => array_column($found['new'], 'item'),
            'state' => $found['memory'],
        ];
    }

    public function preview(array $config, Workspace $workspace, int $limit = 3): array
    {
        [$items] = $this->files($config, $workspace);

        return [
            'total' => count($items),
            'skipped' => 0,
            'events' => array_column(array_slice(array_reverse($items), 0, $limit), 'item'),
            'warning' => $this->warning(count($items)),
        ];
    }

    /**
     * What Check now should point out about a listing, if anything.
     */
    protected function warning(int $total): ?string
    {
        if ($total === 0) {
            return __('nodes.s3_trigger.nothing_listed');
        }

        return null;
    }

    public function subscribe(array $config, Workspace $workspace, string $url, string $secret): array
    {
        throw new RuntimeException(__('nodes.s3_trigger.no_webhooks'));
    }

    public function unsubscribe(array $config, Workspace $workspace, array $subscription): void {}

    public function receive(array $config, Request $request, string $secret): ?array
    {
        return null;
    }

    /**
     * The files the settings name, oldest first, each with an ID that
     * changes when the file is uploaded again and what a run receives for
     * it, and what stands for the place listed, so another bucket, prefix,
     * or storage setting is noticed.
     *
     * @param  array<string, mixed>  $config
     * @return array{0: list<array{id: string, item: array{bucket: string, key: string, name: string, size: int, last_modified: string|null}}>, 1: string}
     *
     * @throws RuntimeException when the settings can't be used, the storage refuses, or the listing is too long
     */
    protected function files(array $config, Workspace $workspace): array
    {
        $credential = $this->credential($workspace, $config['credential'] ?? null);
        $bucket = trim((string) ($config['bucket'] ?? ''));
        $prefix = ltrim(trim((string) ($config['prefix'] ?? '')), '/');

        if ($bucket === '') {
            throw new RuntimeException(__('nodes.s3_upload.bucket_is_empty'));
        }

        if (preg_match(S3Node::BUCKET_NAME, $bucket) !== 1) {
            throw new RuntimeException(__('nodes.s3_upload.not_a_bucket_name', ['bucket' => $bucket]));
        }

        try {
            $listing = $this->storage->listAll($credential, $workspace->addressAllowlist(), $bucket, $prefix, self::MAX_FILES);
        } catch (AwsException $e) {
            throw new RuntimeException($e->getStatusCode() === null
                ? __('nodes.s3_upload.could_not_reach', ['message' => $e->getMessage()])
                : __('nodes.s3_upload.storage_answered', ['status' => $e->getStatusCode(), 'code' => $e->getAwsErrorCode() ?? '', 'message' => $e->getAwsErrorMessage() ?? '']), previous: $e);
        }

        if ($listing['truncated']) {
            throw new RuntimeException(__('nodes.s3_trigger.too_many_files', ['max' => number_format(self::MAX_FILES)]));
        }

        $files = collect($listing['files'])
            ->reject(fn (array $file) => str_ends_with($file['key'], '/'))
            ->sortBy(fn (array $file) => [$file['last_modified'] ?? '', $file['key']])
            ->values();

        $items = [];

        foreach ($files as $file) {
            $items[] = [
                'id' => substr(hash('sha256', $file['key'].'|'.$file['last_modified']), 0, 20),
                'item' => ['bucket' => $bucket, 'key' => $file['key'], 'name' => basename($file['key']), 'size' => $file['size'], 'last_modified' => $file['last_modified']],
            ];
        }

        return [$items, hash('sha256', $credential->id.'|'.$bucket.'|'.$prefix)];
    }

    /**
     * @throws RuntimeException when no S3 storage setting of the workspace is chosen
     */
    protected function credential(Workspace $workspace, mixed $id): Credential
    {
        $credential = is_string($id) && Str::isUuid($id) ? $workspace->credentials()->whereKey($id)->where('type', 's3')->first() : null;

        return $credential ?? throw new RuntimeException(__('nodes.s3_upload.storage_not_found'));
    }
}
