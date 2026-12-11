<?php

namespace App\Engine\Nodes\Actions;

use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Services\WorkflowFiles;
use League\Flysystem\FilesystemException;
use RuntimeException;

/**
 * Writes to a file in an S3 or S3-compatible bucket, replacing any file
 * already at that key: text, such as an XML backup from an HTTP call, or a
 * file, such as a download, whose bytes are streamed as they are.
 */
class UploadToS3 extends S3Node
{
    /**
     * Amazon S3 storage classes an upload can ask for. Other S3-compatible
     * services may accept only some of them.
     *
     * @var list<string>
     */
    public const STORAGE_CLASSES = ['STANDARD', 'INTELLIGENT_TIERING', 'STANDARD_IA', 'ONEZONE_IA', 'GLACIER_IR', 'GLACIER', 'DEEP_ARCHIVE'];

    public static function type(): string
    {
        return 'core.s3_upload';
    }

    public function label(): string
    {
        return __('nodes.s3_upload.upload_to_s3');
    }

    public function description(): string
    {
        return __('nodes.s3_upload.writes_text_to_a_file');
    }

    public function icon(): string
    {
        return 'cloud-arrow-up';
    }

    public function inputs(): array
    {
        return [
            $this->credentialField(),
            $this->bucketField(),
            $this->keyField(),
            new Field('content', __('nodes.s3_upload.content'), Field::TEXTAREA, required: true, templated: true, description: __('nodes.s3_upload.content_help')),
            new Field('content_type', __('nodes.s3_upload.content_type'), Field::TEXT, templated: true, description: __('nodes.s3_upload.content_type_help')),
            new Field('storage_class', __('nodes.s3_upload.storage_class'), Field::SELECT, default: '', options: [
                '' => __('nodes.s3_upload.bucket_default'),
                ...array_combine(self::STORAGE_CLASSES, array_map(fn (string $class) => __('nodes.s3_upload.storage_classes.'.strtolower($class)), self::STORAGE_CLASSES)),
            ], description: __('nodes.s3_upload.storage_class_help')),
        ];
    }

    public function outputs(array $config = []): array
    {
        return [
            new Output('bucket', __('nodes.s3_upload.bucket'), 'string'),
            new Output('key', __('nodes.s3_upload.key'), 'string'),
            new Output('url', __('nodes.s3_upload.url'), 'string'),
            new Output('size', __('nodes.s3_upload.size_in_bytes'), 'number'),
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

        $content = $context->input('content');
        $contentType = trim((string) $context->input('content_type')) ?: null;
        $storageClass = (string) $context->input('storage_class') ?: null;

        if ($storageClass !== null && ! in_array($storageClass, self::STORAGE_CLASSES, true)) {
            return NodeResult::fail(__('nodes.s3_upload.unknown_storage_class', ['class' => $storageClass]), retryable: false);
        }

        $allowlist = $context->workspace()->addressAllowlist();

        try {
            if (WorkflowFiles::isReference($content)) {
                $file = $context->file($content) ?? throw new RuntimeException(__('run_files.file_not_found'));

                return NodeResult::complete($this->storage->putFile($credential, $allowlist, $bucket, $key, $file, $contentType, $storageClass));
            }

            $content = is_array($content) ? (string) json_encode($content, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : (string) $content;

            return NodeResult::complete($this->storage->put($credential, $allowlist, $bucket, $key, $content, $contentType, $storageClass));
        } catch (FilesystemException $e) {
            return $this->failure($e);
        } catch (RuntimeException $e) {
            return NodeResult::fail($e->getMessage(), retryable: false);
        }
    }

    protected function failedMessage(string $message): string
    {
        return __('nodes.s3_upload.upload_failed', ['message' => $message]);
    }
}
