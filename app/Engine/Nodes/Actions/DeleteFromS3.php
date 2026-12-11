<?php

namespace App\Engine\Nodes\Actions;

use App\Engine\Definitions\Output;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use Aws\Exception\AwsException;
use RuntimeException;

/**
 * Deletes a file from an S3 or S3-compatible bucket. Like S3 itself, it
 * succeeds when there is no file at the key.
 */
class DeleteFromS3 extends S3Node
{
    public static function type(): string
    {
        return 'core.s3_delete';
    }

    public function label(): string
    {
        return __('nodes.s3_delete.delete_from_s3');
    }

    public function description(): string
    {
        return __('nodes.s3_delete.deletes_a_file_from_a_bucket');
    }

    public function icon(): string
    {
        return 'trash';
    }

    public function inputs(): array
    {
        return [
            $this->credentialField(),
            $this->bucketField('nodes.s3_delete.bucket_help'),
            $this->keyField('nodes.s3_delete.key_help'),
        ];
    }

    public function outputs(array $config = []): array
    {
        return [
            new Output('bucket', __('nodes.s3_upload.bucket'), 'string'),
            new Output('key', __('nodes.s3_upload.key'), 'string'),
        ];
    }

    public function execute(NodeContext $context): NodeResult
    {
        $target = $this->credentialAndBucket($context);

        if ($target instanceof NodeResult) {
            return $target;
        }

        [$credential, $bucket] = $target;
        $key = $this->key($context);

        if ($key instanceof NodeResult) {
            return $key;
        }

        try {
            $this->storage->delete($credential, $context->workspace()->addressAllowlist(), $bucket, $key);
        } catch (AwsException $e) {
            return $this->failure($e);
        } catch (RuntimeException $e) {
            return NodeResult::fail($e->getMessage(), retryable: false);
        }

        return NodeResult::complete(['bucket' => $bucket, 'key' => $key]);
    }

    protected function failedMessage(string $message): string
    {
        return __('nodes.s3_delete.delete_failed', ['message' => $message]);
    }
}
