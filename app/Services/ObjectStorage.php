<?php

namespace App\Services;

use App\Models\Credential;
use App\Models\WorkflowFile;
use App\Support\AddressAllowlist;
use App\Support\NetworkGuard;
use Aws\Exception\AwsException;
use Aws\Handler\Guzzle\GuzzleHandler;
use Aws\S3\S3Client;
use DateTimeInterface;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use LogicException;
use RuntimeException;

/**
 * Reads and writes a bucket through an S3-compatible storage setting. The
 * address the SDK connects to is vetted like any HTTP call's, and pinned so
 * it cannot change between the check and the request.
 */
class ObjectStorage
{
    /**
     * An AWS SDK handler to use instead of the network, for tests.
     *
     * @var callable|null
     */
    public $handler = null;

    /**
     * A Guzzle handler to send the SDK's HTTP requests through instead of
     * curl, for tests. The network guard still checks every request.
     *
     * @var callable|null
     */
    public $transport = null;

    public function __construct(protected NetworkGuard $guard, protected WorkflowFiles $files) {}

    /**
     * @return array{bucket: string, key: string, url: string, size: int}
     *
     * @throws RuntimeException when the storage address is not allowed
     */
    public function put(Credential $credential, AddressAllowlist $allowlist, string $bucket, string $key, string $contents, ?string $contentType = null, ?string $storageClass = null): array
    {
        $disk = $this->disk($credential->config, $bucket, $allowlist);
        $disk->put($key, $contents, array_filter(['ContentType' => $contentType, 'StorageClass' => $storageClass]));

        return $this->written($bucket, $disk, $key, strlen($contents));
    }

    /**
     * Upload a workflow file, streaming its bytes.
     *
     * @return array{bucket: string, key: string, url: string, size: int}
     */
    public function putFile(Credential $credential, AddressAllowlist $allowlist, string $bucket, string $key, WorkflowFile $file, ?string $contentType = null, ?string $storageClass = null): array
    {
        $disk = $this->disk($credential->config, $bucket, $allowlist);
        $stream = $this->files->readStream($file);

        try {
            $disk->writeStream($key, $stream, array_filter(['ContentType' => $contentType ?? $file->mime, 'StorageClass' => $storageClass]));
        } finally {
            is_resource($stream) && fclose($stream);
        }

        return $this->written($bucket, $disk, $key, $file->size);
    }

    /**
     * Save an object to a file on local disk, streaming it, so an object
     * over the limit is refused before its bytes are fetched.
     *
     * @return array{size: int, content_type: string|null}
     *
     * @throws RuntimeException when the object is larger than $maxBytes
     * @throws AwsException when the service refuses, such as with NoSuchKey
     */
    public function download(Credential $credential, AddressAllowlist $allowlist, string $bucket, string $key, string $path, int $maxBytes): array
    {
        $result = $this->client($credential, $allowlist, $bucket)->getObject(['Bucket' => $bucket, 'Key' => $key, '@http' => ['stream' => true]]);
        $tooLarge = fn () => new RuntimeException(__('run_files.too_large', ['limit' => round($maxBytes / 1048576).' MB']));

        if ((int) ($result['ContentLength'] ?? 0) > $maxBytes) {
            throw $tooLarge();
        }

        $source = $result['Body']->detach();
        $target = fopen($path, 'wb') ?: throw new RuntimeException(__('run_files.no_temporary_file'));
        $size = 0;

        try {
            while (is_resource($source) && ! feof($source) && ($chunk = fread($source, 1048576)) !== false) {
                $size += strlen($chunk);

                if ($size > $maxBytes) {
                    throw $tooLarge();
                }

                fwrite($target, $chunk);
            }
        } finally {
            is_resource($source) && fclose($source);
            fclose($target);
        }

        return ['size' => $size, 'content_type' => ($result['ContentType'] ?? null) ?: null];
    }

    /**
     * The objects of a bucket whose keys start with $prefix, in key order.
     *
     * @return array{files: list<array{key: string, size: int, last_modified: string|null}>, truncated: bool}
     *
     * @throws AwsException when the service refuses
     */
    public function list(Credential $credential, AddressAllowlist $allowlist, string $bucket, string $prefix, int $limit): array
    {
        $page = $this->listPage($this->client($credential, $allowlist, $bucket), $bucket, $prefix, $limit, null);

        return ['files' => array_slice($page['files'], 0, $limit), 'truncated' => $page['next'] !== null];
    }

    /**
     * Every object of a bucket whose key starts with $prefix, read a page
     * at a time, up to $max of them. truncated says the bucket holds more.
     *
     * @return array{files: list<array{key: string, size: int, last_modified: string|null}>, truncated: bool}
     *
     * @throws AwsException when the service refuses
     */
    public function listAll(Credential $credential, AddressAllowlist $allowlist, string $bucket, string $prefix, int $max): array
    {
        $client = $this->client($credential, $allowlist, $bucket);
        $files = [];
        $next = null;

        do {
            $page = $this->listPage($client, $bucket, $prefix, min(1000, $max - count($files) + 1), $next);
            $files = [...$files, ...$page['files']];
            $next = $page['next'];
        } while ($next !== null && $next !== '' && count($files) <= $max);

        return ['files' => array_slice($files, 0, $max), 'truncated' => count($files) > $max || $next !== null];
    }

    /**
     * One page of a listing, and the token that asks for the page after it,
     * or null on the last.
     *
     * @return array{files: list<array{key: string, size: int, last_modified: string|null}>, next: string|null}
     */
    protected function listPage(S3Client $client, string $bucket, string $prefix, int $limit, ?string $token): array
    {
        $result = $client->listObjectsV2(array_filter([
            'Bucket' => $bucket,
            'Prefix' => $prefix,
            'MaxKeys' => $limit,
            'ContinuationToken' => $token,
        ], fn (mixed $value) => $value !== '' && $value !== null));

        $files = array_map(function (array $object) {
            $modified = $object['LastModified'] ?? null;

            return [
                'key' => (string) $object['Key'],
                'size' => (int) ($object['Size'] ?? 0),
                'last_modified' => $modified instanceof DateTimeInterface ? $modified->format(DATE_ATOM) : ($modified === null ? null : (string) $modified),
            ];
        }, $result['Contents'] ?? []);

        $truncated = (bool) ($result['IsTruncated'] ?? false);

        return ['files' => array_values($files), 'next' => $truncated ? ((string) ($result['NextContinuationToken'] ?? '') ?: '') : null];
    }

    /**
     * Delete an object. Like S3 itself, this succeeds when there is none.
     *
     * @throws AwsException when the service refuses
     */
    public function delete(Credential $credential, AddressAllowlist $allowlist, string $bucket, string $key): void
    {
        $this->client($credential, $allowlist, $bucket)->deleteObject(['Bucket' => $bucket, 'Key' => $key]);
    }

    protected function client(Credential $credential, AddressAllowlist $allowlist, string $bucket): S3Client
    {
        $disk = $this->disk($credential->config, $bucket, $allowlist);

        return $disk instanceof AwsS3V3Adapter ? $disk->getClient() : throw new LogicException('The storage disk is not an S3 disk.');
    }

    /**
     * @return array{bucket: string, key: string, url: string, size: int}
     */
    protected function written(string $bucket, Filesystem $disk, string $key, int $size): array
    {
        return [
            'bucket' => $bucket,
            'key' => $key,
            'url' => $disk->url($key),
            'size' => $size,
        ];
    }

    /**
     * @param  array<string, mixed>  $config  the storage setting's config
     */
    public function disk(array $config, string $bucket, AddressAllowlist $allowlist): Filesystem
    {
        return Storage::build($this->diskConfig($config, $bucket, $allowlist));
    }

    /**
     * The Laravel disk config for a bucket reached through a storage setting.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public function diskConfig(array $config, string $bucket, AddressAllowlist $allowlist): array
    {
        $pathStyle = ($config['path_style'] ?? 'no') === 'yes';
        $region = trim((string) ($config['region'] ?? '')) ?: 'us-east-1';
        // Amazon S3 gets its regional endpoint spelled out, so the SDK
        // connects to the exact host vetted and pinned below.
        $endpoint = rtrim(trim((string) ($config['endpoint'] ?? '')), '/') ?: "https://s3.{$region}.amazonaws.com";
        $target = $this->guard->check($this->requestUrl($endpoint, $bucket, $pathStyle), $allowlist);
        $ip = str_contains($target['ip'], ':') ? "[{$target['ip']}]" : $target['ip'];

        return array_filter([
            'driver' => 's3',
            'key' => (string) ($config['access_key_id'] ?? ''),
            'secret' => (string) ($config['secret_access_key'] ?? ''),
            'region' => $region,
            'bucket' => $bucket,
            'endpoint' => $endpoint,
            'use_path_style_endpoint' => $pathStyle,
            'throw' => true,
            'http' => [
                'connect_timeout' => 10,
                'timeout' => 120,
                'curl' => [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$ip}"]],
            ],
            'handler' => $this->handler,
            // The SDK decides the host itself: a bucket that can't be a
            // subdomain, such as one with dots, goes in the path instead.
            // So check and pin each request it actually sends.
            'http_handler' => $this->handler === null ? $this->guardedHttpHandler($allowlist) : null,
        ], fn (mixed $value) => $value !== null);
    }

    protected function guardedHttpHandler(AddressAllowlist $allowlist): GuzzleHandler
    {
        $stack = HandlerStack::create($this->transport);
        $stack->push($this->guard->middleware($allowlist), 'network_guard');

        return new GuzzleHandler(new Client(['handler' => $stack]));
    }

    /**
     * Where requests for the bucket go: the endpoint itself for path-style
     * addresses, else the bucket as a subdomain of it.
     */
    protected function requestUrl(string $endpoint, string $bucket, bool $pathStyle): string
    {
        if ($pathStyle) {
            return $endpoint;
        }

        $parts = parse_url($endpoint) ?: [];
        $port = isset($parts['port']) ? ":{$parts['port']}" : '';

        return ($parts['scheme'] ?? 'https').'://'.$bucket.'.'.($parts['host'] ?? '').$port;
    }
}
