<?php

namespace App\Engine\Nodes\Actions;

use App\Engine\Definitions\Field;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Engine\RetryPolicy;
use App\Enums\NodeKind;
use App\Models\Credential;
use App\Services\ObjectStorage;
use Aws\Exception\AwsException;
use League\Flysystem\FilesystemException;
use Throwable;

/**
 * What the nodes that read or write a bucket share: the storage setting and
 * bucket they take, the checks on both, and how an answer from the storage
 * service becomes a failed step.
 */
abstract class S3Node extends Node
{
    /**
     * What a bucket name may look like. The name becomes part of the address
     * the request goes to, so nothing else is let through.
     */
    public const BUCKET_NAME = '/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/';

    public function __construct(protected ObjectStorage $storage) {}

    public function kind(): NodeKind
    {
        return NodeKind::Action;
    }

    public function category(): string
    {
        return __('nodes.s3_upload.storage');
    }

    public function timeout(): int
    {
        return 180;
    }

    /**
     * The message of a step that failed on something other than an answer
     * from the storage service, such as "The upload failed: :message".
     */
    abstract protected function failedMessage(string $message): string;

    protected function credentialField(): Field
    {
        return new Field('credential', __('nodes.s3_upload.storage'), Field::CREDENTIAL, required: true, credentialTypes: ['s3'], description: __('nodes.s3_upload.add_one_under_credentials'));
    }

    protected function bucketField(string $helpKey = 'nodes.s3_upload.bucket_help'): Field
    {
        return new Field('bucket', __('nodes.s3_upload.bucket'), Field::TEXT, required: true, templated: true, description: __($helpKey));
    }

    protected function keyField(string $helpKey = 'nodes.s3_upload.key_help'): Field
    {
        return new Field('key', __('nodes.s3_upload.key'), Field::TEXT, required: true, templated: true, description: __($helpKey));
    }

    /**
     * The storage setting and the bucket the node's inputs name, or the
     * failed step when either is missing or not usable.
     *
     * @return array{0: Credential, 1: string}|NodeResult
     */
    protected function credentialAndBucket(NodeContext $context): array|NodeResult
    {
        $credential = $context->credential($context->input('credential'));

        if (! $credential || $credential->type !== 's3') {
            return NodeResult::fail(__('nodes.s3_upload.storage_not_found'), retryable: false);
        }

        $bucket = trim((string) $context->input('bucket'));

        if ($bucket === '') {
            return NodeResult::fail(__('nodes.s3_upload.bucket_is_empty'), retryable: false);
        }

        if (preg_match(self::BUCKET_NAME, $bucket) !== 1) {
            return NodeResult::fail(__('nodes.s3_upload.not_a_bucket_name', ['bucket' => $bucket]), retryable: false);
        }

        return [$credential, $bucket];
    }

    /**
     * The key the node's input names, without a leading slash, or the failed
     * step when it is empty.
     */
    protected function key(NodeContext $context): string|NodeResult
    {
        $key = ltrim(trim((string) $context->input('key')), '/');

        return $key === '' ? NodeResult::fail(__('nodes.s3_upload.key_is_empty'), retryable: false) : $key;
    }

    /**
     * Turn the storage service's answer into a failed step. Server errors,
     * rate limits, timeouts, and connection problems may be retried.
     */
    protected function failure(Throwable $exception): NodeResult
    {
        $aws = $exception instanceof FilesystemException ? $exception->getPrevious() : $exception;

        if (! $aws instanceof AwsException) {
            return NodeResult::fail($this->failedMessage($exception->getMessage()));
        }

        $status = $aws->getStatusCode();

        if ($status === null) {
            return NodeResult::fail(__('nodes.s3_upload.could_not_reach', ['message' => $aws->getMessage()]));
        }

        return NodeResult::fail(
            __('nodes.s3_upload.storage_answered', ['status' => $status, 'code' => $aws->getAwsErrorCode() ?? '', 'message' => $aws->getAwsErrorMessage() ?? '']),
            retryable: RetryPolicy::isRetryableStatus($status) || $aws->getAwsErrorCode() === 'SlowDown',
        );
    }
}
