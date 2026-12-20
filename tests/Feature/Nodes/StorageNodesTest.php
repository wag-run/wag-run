<?php

namespace Tests\Feature\Nodes;

use App\Enums\ExecutionStatus;
use App\Models\Credential;
use App\Models\Execution;
use App\Models\WorkflowFile;
use App\Models\Workspace;
use App\Services\ObjectStorage;
use App\Support\HostResolver;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use DateTimeImmutable;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class StorageNodesTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    /**
     * What each request to the storage service carried.
     *
     * @var list<array{command: string, bucket: mixed, key: mixed, body: string, content_type: mixed, storage_class: mixed, url: string}>
     */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return match ($host) {
                    'backups.s3.us-east-1.amazonaws.com', 'archive.s3.us-east-1.amazonaws.com' => ['52.216.1.1'],
                    'minio.corp.internal' => ['10.20.0.9'],
                    default => parent::resolve($host),
                };
            }
        });
    }

    /**
     * Answer every storage request with $answer, a result or an exception.
     */
    private function storageAnswers(callable $answer): void
    {
        $storage = $this->app->make(ObjectStorage::class);
        $storage->handler = new MockHandler([function (CommandInterface $command, RequestInterface $request) use ($answer) {
            $this->sent[] = [
                'command' => $command->getName(),
                'bucket' => $command['Bucket'],
                'key' => $command['Key'],
                'body' => (string) $command['Body'],
                'content_type' => $command['ContentType'],
                'storage_class' => $command['StorageClass'],
                'url' => (string) $request->getUri(),
            ];

            return $answer($command);
        }]);
        $this->app->instance(ObjectStorage::class, $storage);
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, int>|null  $retry
     */
    private function runUpload(Workspace $workspace, array $config, array $input = [], ?array $retry = null): Execution
    {
        return $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'upload' => ['core.s3_upload', ['credential' => $this->settingId('backups'), 'bucket' => 'backups', ...$config], $retry]],
            ['start->upload'],
        ), $workspace), ['values' => $input]);
    }

    public function test_uploads_templated_content_to_the_key_on_amazon_s3(): void
    {
        $this->storageAnswers(fn () => new Result([]));
        $workspace = Workspace::factory()->create();
        Credential::factory()->for($workspace)->s3()->create(['id' => $this->settingId('backups'), 'description' => 'backups']);

        $execution = $this->runUpload($workspace, [
            'key' => '/opnsense/{{ trigger.values.host }}.xml',
            'content' => '{{ trigger.values.xml }}',
            'content_type' => 'application/xml',
        ], ['host' => 'fw1', 'xml' => '<opnsense><system/></opnsense>']);

        $this->assertSame([[
            'command' => 'PutObject',
            'bucket' => 'backups',
            'key' => 'opnsense/fw1.xml',
            'body' => '<opnsense><system/></opnsense>',
            'content_type' => 'application/xml',
            'storage_class' => null,
            'url' => 'https://backups.s3.us-east-1.amazonaws.com/opnsense/fw1.xml',
        ]], $this->sent);
        $this->assertSame(
            ['bucket' => 'backups', 'key' => 'opnsense/fw1.xml', 'url' => 'https://backups.s3.us-east-1.amazonaws.com/opnsense/fw1.xml', 'size' => 30],
            $this->stepFor($execution, 'upload')->output,
        );
    }

    public function test_one_storage_setting_uploads_to_the_bucket_each_node_names(): void
    {
        $workspace = Workspace::factory()->create();
        Credential::factory()->for($workspace)->s3()->create(['id' => $this->settingId('backups'), 'description' => 'backups']);

        $this->storageAnswers(fn () => new Result([]));
        $this->runUpload($workspace, ['key' => 'config.xml', 'content' => '<a/>']);
        $this->storageAnswers(fn () => new Result([]));
        $execution = $this->runUpload($workspace, ['bucket' => '{{ trigger.values.bucket }}', 'key' => 'config.xml', 'content' => '<a/>'], ['bucket' => 'archive']);

        $this->assertSame(['backups', 'archive'], array_column($this->sent, 'bucket'));
        $this->assertSame('https://archive.s3.us-east-1.amazonaws.com/config.xml', $this->sent[1]['url']);
        $this->assertSame('archive', $this->stepFor($execution, 'upload')->output['bucket']);
    }

    public function test_refuses_a_missing_or_malformed_bucket_name_without_sending_anything(): void
    {
        $this->storageAnswers(fn () => new Result([]));
        $workspace = Workspace::factory()->create();
        Credential::factory()->for($workspace)->s3()->create(['id' => $this->settingId('backups'), 'description' => 'backups']);

        $empty = $this->runUpload($workspace, ['bucket' => '{{ trigger.values.bucket }}', 'key' => 'config.xml', 'content' => '<a/>']);
        $malformed = $this->runUpload($workspace, ['bucket' => 'evil.example/x', 'key' => 'config.xml', 'content' => '<a/>'], retry: ['max_retries' => 3]);

        $this->assertSame(1, $malformed->steps()->where('node_id', 'upload')->count());
        $this->assertSame('The bucket is empty.', $empty->error['message']);
        $this->assertSame('"evil.example/x" is not a bucket name. Use 3 to 63 lowercase letters, numbers, dots, and hyphens.', $malformed->error['message']);
        $this->assertSame([], $this->sent);
    }

    public function test_sends_the_chosen_storage_class_for_text_and_files(): void
    {
        Storage::fake('workflow_files');
        $this->storageAnswers(fn () => new Result([]));
        $workspace = Workspace::factory()->create();
        Credential::factory()->for($workspace)->s3()->create(['id' => $this->settingId('backups'), 'description' => 'backups']);

        $this->runUpload($workspace, ['key' => 'config.xml', 'content' => '<a/>', 'storage_class' => 'GLACIER']);
        $this->storageAnswers(fn () => new Result([]));
        $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger',
                'make' => ['core.create_file', ['name' => 'config.tar', 'content' => 'tar bytes']],
                'upload' => ['core.s3_upload', ['credential' => $this->settingId('backups'), 'bucket' => 'backups', 'key' => 'config.tar', 'content' => '{{ nodes.make.output.file }}', 'storage_class' => 'DEEP_ARCHIVE']]],
            ['start->make', 'make->upload'],
        ), $workspace));

        $this->assertSame(['GLACIER', 'DEEP_ARCHIVE'], array_column($this->sent, 'storage_class'));
    }

    public function test_refuses_a_storage_class_it_does_not_know(): void
    {
        $this->storageAnswers(fn () => new Result([]));
        $workspace = Workspace::factory()->create();
        Credential::factory()->for($workspace)->s3()->create(['id' => $this->settingId('backups'), 'description' => 'backups']);

        $execution = $this->runUpload($workspace, ['key' => 'config.xml', 'content' => '<a/>', 'storage_class' => 'COLD']);

        $this->assertSame('"COLD" is not a storage class this node can use.', $execution->error['message']);
        $this->assertSame([], $this->sent);
    }

    public function test_an_s3_compatible_endpoint_on_an_internal_address_needs_the_workspace_allowlist(): void
    {
        $this->storageAnswers(fn () => new Result([]));
        $minio = ['endpoint' => 'http://minio.corp.internal:9000', 'path_style' => 'yes'];

        $blocked = Workspace::factory()->create();
        Credential::factory()->for($blocked)->s3($minio)->create(['id' => $this->settingId('backups'), 'description' => 'backups']);
        $execution = $this->runUpload($blocked, ['key' => 'config.xml', 'content' => '<a/>']);

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertStringContainsString('10.20.0.9', $execution->error['message']);
        $this->assertSame([], $this->sent);

        $allowed = Workspace::factory()->create(['internal_allowlist' => ['*.corp.internal']]);
        Credential::query()->delete();
        Credential::factory()->for($allowed)->s3($minio)->create(['id' => $this->settingId('backups'), 'description' => 'backups']);
        $execution = $this->runUpload($allowed, ['key' => 'config.xml', 'content' => '<a/>']);

        $this->assertSame(ExecutionStatus::Complete, $execution->status);
        $this->assertSame('http://minio.corp.internal:9000/backups/config.xml', $this->sent[0]['url']);
    }

    public function test_a_refused_upload_reports_the_service_answer_without_the_secret_key(): void
    {
        $this->storageAnswers(fn (CommandInterface $command) => new S3Exception('Access Denied', $command, [
            'code' => 'AccessDenied',
            'message' => 'Access Denied',
            'response' => new Response(403),
        ]));
        $workspace = Workspace::factory()->create();
        $credential = Credential::factory()->for($workspace)->s3()->create(['id' => $this->settingId('backups'), 'description' => 'backups']);

        $execution = $this->runUpload($workspace, ['key' => 'config.xml', 'content' => '<a/>'], retry: ['max_retries' => 3]);

        $this->assertSame(1, $execution->steps()->where('node_id', 'upload')->count());
        $this->assertSame('The storage service answered 403 AccessDenied: Access Denied', $execution->error['message']);
        $this->assertStringNotContainsString($credential->config['secret_access_key'], json_encode($execution->steps()->get()->toArray()));
    }

    public function test_fails_when_the_storage_setting_is_missing(): void
    {
        $this->storageAnswers(fn () => new Result([]));
        $workspace = Workspace::factory()->create();
        Credential::factory()->for($workspace)->create(['id' => $this->settingId('backups'), 'description' => 'backups']);

        $execution = $this->runUpload($workspace, ['key' => 'config.xml', 'content' => '<a/>']);

        $this->assertSame('The storage chosen on this node no longer exists. Choose another in the node\'s settings.', $execution->error['message']);
        $this->assertSame([], $this->sent);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function runNode(Workspace $workspace, string $type, array $config): Execution
    {
        return $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'node' => [$type, ['credential' => $this->settingId('backups'), 'bucket' => 'backups', ...$config]]],
            ['start->node'],
        ), $workspace));
    }

    private function backupsWorkspace(): Workspace
    {
        $workspace = Workspace::factory()->create();
        Credential::factory()->for($workspace)->s3()->create(['id' => $this->settingId('backups'), 'description' => 'backups']);

        return $workspace;
    }

    /**
     * The storage service decides the host itself: a bucket that can't be a
     * subdomain, such as one with dots or shaped like an IP address, goes in
     * the path of the endpoint instead.
     */
    #[TestWith(['http://storage.example.net:8080', '1.2.3.4'])]
    #[TestWith(['https://storage.example.net', 'logs.archive'])]
    public function test_every_request_is_checked_at_the_host_it_actually_goes_to(string $endpoint, string $bucket): void
    {
        Storage::fake('workflow_files');
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return match (true) {
                    $host === 'storage.example.net' => ['10.0.0.5'],
                    str_ends_with($host, '.storage.example.net') => ['93.184.215.99'],
                    default => [],
                };
            }
        });
        $sent = [];
        $storage = $this->app->make(ObjectStorage::class);
        $storage->transport = function (RequestInterface $request, array $options) use (&$sent) {
            $sent[] = ['url' => (string) $request->getUri(), 'pin' => $options['curl'][CURLOPT_RESOLVE] ?? null];

            return Create::promiseFor(new Response(200, ['Content-Type' => 'text/plain', 'Content-Length' => '2'], 'ok'));
        };
        $this->app->instance(ObjectStorage::class, $storage);
        $workspace = Workspace::factory()->create();
        Credential::factory()->for($workspace)->s3(['endpoint' => $endpoint])->create(['id' => $this->settingId('backups'), 'description' => 'backups']);

        $refused = $this->runNode($workspace, 'core.s3_download', ['bucket' => $bucket, 'key' => 'admin/export']);

        $this->assertSame(ExecutionStatus::Failed, $refused->status);
        $this->assertStringContainsString('10.0.0.5', $refused->error['message']);
        $this->assertSame([], $sent);

        $downloaded = $this->runNode($workspace, 'core.s3_download', ['bucket' => 'backups', 'key' => 'config.xml']);

        $this->assertSame(ExecutionStatus::Complete, $downloaded->status, json_encode($downloaded->error));
        $host = parse_url($endpoint, PHP_URL_HOST);
        $this->assertStringStartsWith("backups.{$host}", (string) parse_url($sent[0]['url'], PHP_URL_HOST));
        $this->assertSame(["backups.{$host}:".(parse_url($endpoint, PHP_URL_PORT) ?? 443).':93.184.215.99'], $sent[0]['pin']);
    }

    public function test_downloads_an_object_as_a_workflow_file(): void
    {
        Storage::fake('workflow_files');
        $this->storageAnswers(fn () => new Result(['Body' => Utils::streamFor('<a/>'), 'ContentLength' => 4, 'ContentType' => 'application/xml']));
        $workspace = $this->backupsWorkspace();

        $execution = $this->runNode($workspace, 'core.s3_download', ['key' => '/opnsense/config.xml']);

        $output = $this->stepFor($execution, 'node')->output;
        $file = WorkflowFile::query()->firstOrFail();

        $this->assertSame('GetObject', $this->sent[0]['command']);
        $this->assertSame('opnsense/config.xml', $this->sent[0]['key']);
        $this->assertSame('https://backups.s3.us-east-1.amazonaws.com/opnsense/config.xml', $this->sent[0]['url']);
        $this->assertSame(['kind' => 'file', 'id' => $file->id, 'name' => 'config.xml', 'mime' => 'application/xml', 'size' => 4], $output['file']);
        $this->assertSame(['backups', 'opnsense/config.xml', 4, 'application/xml'], [$output['bucket'], $output['key'], $output['size'], $output['content_type']]);
        $this->assertSame('<a/>', Storage::disk('workflow_files')->get($file->path));
    }

    public function test_download_fails_without_retrying_when_the_object_is_missing(): void
    {
        Storage::fake('workflow_files');
        $this->storageAnswers(fn (CommandInterface $command) => new S3Exception('missing', $command, [
            'code' => 'NoSuchKey',
            'response' => new Response(404),
        ]));
        $workspace = $this->backupsWorkspace();

        $execution = $this->runNode($workspace, 'core.s3_download', ['key' => 'gone.xml']);

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertSame('There is no file at "gone.xml" in the bucket "backups".', $execution->error['message']);
        $this->assertSame(0, WorkflowFile::query()->count());
    }

    public function test_download_refuses_an_object_over_the_file_size_limit(): void
    {
        Storage::fake('workflow_files');
        config(['workflows.files.max_bytes' => 3]);
        $this->storageAnswers(fn () => new Result(['Body' => Utils::streamFor('<a/>'), 'ContentLength' => 4]));
        $workspace = $this->backupsWorkspace();

        $execution = $this->runNode($workspace, 'core.s3_download', ['key' => 'big.bin']);

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertStringContainsString('limit', $execution->error['message']);
        $this->assertSame(0, WorkflowFile::query()->count());
    }

    public function test_lists_files_under_a_prefix_with_iso_dates(): void
    {
        $this->storageAnswers(fn () => new Result([
            'IsTruncated' => false,
            'Contents' => [
                ['Key' => 'logs/a.txt', 'Size' => 10, 'LastModified' => new DateTimeImmutable('2026-11-27T09:30:00+00:00')],
                ['Key' => 'logs/b.txt', 'Size' => 20, 'LastModified' => new DateTimeImmutable('2026-11-28T09:30:00+00:00')],
            ],
        ]));
        $workspace = $this->backupsWorkspace();

        $execution = $this->runNode($workspace, 'core.s3_list', ['prefix' => '/logs/']);

        $this->assertSame('ListObjectsV2', $this->sent[0]['command']);
        $this->assertStringContainsString('prefix=logs%2F', $this->sent[0]['url']);
        $this->assertStringContainsString('max-keys=100', $this->sent[0]['url']);
        $this->assertSame([
            'files' => [
                ['key' => 'logs/a.txt', 'size' => 10, 'last_modified' => '2026-11-27T09:30:00+00:00'],
                ['key' => 'logs/b.txt', 'size' => 20, 'last_modified' => '2026-11-28T09:30:00+00:00'],
            ],
            'count' => 2,
            'truncated' => false,
        ], $this->stepFor($execution, 'node')->output);
    }

    public function test_list_caps_the_limit_and_reports_a_truncated_listing(): void
    {
        $this->storageAnswers(fn () => new Result(['IsTruncated' => true, 'Contents' => [['Key' => 'a', 'Size' => 1]]]));
        $workspace = $this->backupsWorkspace();

        $execution = $this->runNode($workspace, 'core.s3_list', ['limit' => 5000]);

        $this->assertStringContainsString('max-keys=1000', $this->sent[0]['url']);
        $this->assertTrue($this->stepFor($execution, 'node')->output['truncated']);
        $this->assertSame(1, $this->stepFor($execution, 'node')->output['count']);
    }

    public function test_deletes_an_object_and_reports_its_bucket_and_key(): void
    {
        $this->storageAnswers(fn () => new Result([]));
        $workspace = $this->backupsWorkspace();

        $execution = $this->runNode($workspace, 'core.s3_delete', ['key' => '/old/config.xml']);

        $this->assertSame('DeleteObject', $this->sent[0]['command']);
        $this->assertSame('old/config.xml', $this->sent[0]['key']);
        $this->assertSame(['bucket' => 'backups', 'key' => 'old/config.xml'], $this->stepFor($execution, 'node')->output);
    }

    public function test_the_new_nodes_share_the_bucket_check_and_error_translation(): void
    {
        $this->storageAnswers(fn (CommandInterface $command) => new S3Exception('Access Denied', $command, [
            'code' => 'AccessDenied',
            'message' => 'Access Denied',
            'response' => new Response(403),
        ]));
        $workspace = $this->backupsWorkspace();

        $malformed = $this->runNode($workspace, 'core.s3_delete', ['bucket' => 'evil.example/x', 'key' => 'a']);
        $refused = $this->runNode($workspace, 'core.s3_list', []);

        $this->assertSame('"evil.example/x" is not a bucket name. Use 3 to 63 lowercase letters, numbers, dots, and hyphens.', $malformed->error['message']);
        $this->assertSame('The storage service answered 403 AccessDenied: Access Denied', $refused->error['message']);
        $this->assertCount(1, $this->sent);
    }
}
