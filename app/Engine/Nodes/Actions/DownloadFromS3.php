<?php

namespace App\Engine\Nodes\Actions;

use App\Engine\Definitions\Output;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use Aws\Exception\AwsException;
use RuntimeException;

/**
 * Saves a file from an S3 or S3-compatible bucket as a workflow file, which
 * later nodes can attach, upload, or send on.
 */
class DownloadFromS3 extends S3Node
{
    public static function type(): string
    {
        return 'core.s3_download';
    }

    public function label(): string
    {
        return __('nodes.s3_download.download_from_s3');
    }

    public function description(): string
    {
        return __('nodes.s3_download.saves_a_file_from_a_bucket');
    }

    public function icon(): string
    {
        return 'cloud-arrow-down';
    }

    public function inputs(): array
    {
        return [
            $this->credentialField(),
            $this->bucketField('nodes.s3_download.bucket_help'),
            $this->keyField('nodes.s3_download.key_help'),
        ];
    }

    public function outputs(array $config = []): array
    {
        return [
            new Output('file', __('nodes.s3_download.file'), 'file', __('nodes.s3_download.file_help')),
            new Output('bucket', __('nodes.s3_upload.bucket'), 'string'),
            new Output('key', __('nodes.s3_upload.key'), 'string'),
            new Output('size', __('nodes.s3_upload.size_in_bytes'), 'number'),
            new Output('content_type', __('nodes.s3_upload.content_type'), 'string'),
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

        $path = tempnam(sys_get_temp_dir(), 'wag-s3-');

        if ($path === false) {
            return NodeResult::fail(__('run_files.no_temporary_file'));
        }

        try {
            $object = $this->storage->download($credential, $context->workspace()->addressAllowlist(), $bucket, $key, $path, (int) config('workflows.files.max_bytes'));
            $file = $context->storeFilePath($path, basename($key), $object['content_type']);

            return NodeResult::complete(['file' => $file, 'bucket' => $bucket, 'key' => $key, 'size' => $file['size'], 'content_type' => $file['mime']]);
        } catch (AwsException $e) {
            if ($e->getStatusCode() === 404 || in_array($e->getAwsErrorCode(), ['NoSuchKey', 'NotFound'], true)) {
                return NodeResult::fail(__('nodes.s3_download.no_such_file', ['key' => $key, 'bucket' => $bucket]), retryable: false);
            }

            return $this->failure($e);
        } catch (RuntimeException $e) {
            return NodeResult::fail($e->getMessage(), retryable: false);
        } finally {
            is_file($path) && @unlink($path);
        }
    }

    protected function failedMessage(string $message): string
    {
        return __('nodes.s3_download.download_failed', ['message' => $message]);
    }
}
