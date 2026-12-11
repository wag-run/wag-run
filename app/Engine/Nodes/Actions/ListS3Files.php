<?php

namespace App\Engine\Nodes\Actions;

use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use Aws\Exception\AwsException;
use RuntimeException;

/**
 * Lists the files in an S3 or S3-compatible bucket, optionally only those
 * whose keys start with a prefix.
 */
class ListS3Files extends S3Node
{
    public const DEFAULT_LIMIT = 100;

    public const MAX_LIMIT = 1000;

    public static function type(): string
    {
        return 'core.s3_list';
    }

    public function label(): string
    {
        return __('nodes.s3_list.list_s3_files');
    }

    public function description(): string
    {
        return __('nodes.s3_list.lists_the_files_in_a_bucket');
    }

    public function icon(): string
    {
        return 'queue-list';
    }

    public function inputs(): array
    {
        return [
            $this->credentialField(),
            $this->bucketField('nodes.s3_list.bucket_help'),
            new Field('prefix', __('nodes.s3_list.prefix'), Field::TEXT, templated: true, description: __('nodes.s3_list.prefix_help')),
            new Field('limit', __('nodes.s3_list.limit'), Field::NUMBER, default: self::DEFAULT_LIMIT, description: __('nodes.s3_list.limit_help', ['max' => self::MAX_LIMIT])),
        ];
    }

    public function outputs(array $config = []): array
    {
        return [
            new Output('files', __('nodes.s3_list.files'), 'array', __('nodes.s3_list.files_help')),
            new Output('count', __('nodes.s3_list.count'), 'number'),
            new Output('truncated', __('nodes.s3_list.truncated'), 'boolean', __('nodes.s3_list.truncated_help')),
        ];
    }

    public function execute(NodeContext $context): NodeResult
    {
        $target = $this->credentialAndBucket($context);

        if ($target instanceof NodeResult) {
            return $target;
        }

        [$credential, $bucket] = $target;
        $prefix = ltrim(trim((string) $context->input('prefix')), '/');
        $limit = (int) $context->input('limit', self::DEFAULT_LIMIT);
        $limit = $limit < 1 ? self::DEFAULT_LIMIT : min($limit, self::MAX_LIMIT);

        try {
            $listing = $this->storage->list($credential, $context->workspace()->addressAllowlist(), $bucket, $prefix, $limit);
        } catch (AwsException $e) {
            return $this->failure($e);
        } catch (RuntimeException $e) {
            return NodeResult::fail($e->getMessage(), retryable: false);
        }

        return NodeResult::complete([
            'files' => $listing['files'],
            'count' => count($listing['files']),
            'truncated' => $listing['truncated'],
        ]);
    }

    protected function failedMessage(string $message): string
    {
        return __('nodes.s3_list.listing_failed', ['message' => $message]);
    }
}
