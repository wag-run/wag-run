<?php

namespace Tests\Feature\Nodes;

use App\Engine\Nodes\Triggers\S3Trigger;
use App\Enums\WorkspaceRole;
use App\Jobs\PollTrigger;
use App\Models\Credential;
use App\Models\Execution;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTrigger;
use App\Models\Workspace;
use App\Services\ObjectStorage;
use App\Services\Workflows;
use App\Support\HostResolver;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use DateTimeImmutable;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Psr\Http\Message\RequestInterface;
use Tests\Concerns\EditsWorkflows;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class S3TriggerTest extends TestCase
{
    use EditsWorkflows, RefreshDatabase, RunsWorkflows;

    private Workspace $workspace;

    /**
     * The address of each request to the storage service.
     *
     * @var list<string>
     */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return $host === 'inbox.s3.us-east-1.amazonaws.com' ? ['52.216.1.1'] : parent::resolve($host);
            }
        });

        $this->workspace = Workspace::factory()->create();
        Credential::factory()->for($this->workspace)->s3()->create(['id' => $this->settingId('inbox'), 'description' => 'inbox']);
    }

    /**
     * Answer the storage requests that follow, one answer each, in order.
     *
     * @param  list<Result|S3Exception|callable(CommandInterface): (Result|S3Exception)>  $answers
     */
    private function storageAnswers(array $answers): void
    {
        $storage = $this->app->make(ObjectStorage::class);
        $storage->handler = new MockHandler(array_map(fn (mixed $answer) => function (CommandInterface $command, RequestInterface $request) use ($answer) {
            $this->sent[] = (string) $request->getUri();

            return is_callable($answer) ? $answer($command) : $answer;
        }, $answers));
        $this->app->instance(ObjectStorage::class, $storage);
    }

    /**
     * A listing of files, each a key and the day of December 2026 it was uploaded.
     *
     * @param  array<string, int>  $files
     */
    private function listing(array $files, ?string $next = null): Result
    {
        return new Result([
            'IsTruncated' => $next !== null,
            'NextContinuationToken' => $next,
            'Contents' => array_map(
                fn (string $key, int $day) => ['Key' => $key, 'Size' => 10 * $day, 'LastModified' => new DateTimeImmutable(sprintf('2026-12-%02dT09:30:00+00:00', $day))],
                array_keys($files),
                $files,
            ),
        ]);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function config(array $config = []): array
    {
        return ['credential' => $this->settingId('inbox'), 'bucket' => 'inbox', ...$config];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function publishWith(array $config = []): Workflow
    {
        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(['new' => ['core.s3_trigger', $this->config($config)]])]);
        app(Workflows::class)->publish($workflow);

        return $workflow;
    }

    private function poll(Workflow $workflow): WorkflowTrigger
    {
        $trigger = WorkflowTrigger::query()->where('workflow_id', $workflow->id)->sole();
        PollTrigger::dispatchSync($trigger->id);

        return $trigger->refresh();
    }

    /**
     * @return list<array<string, mixed>> what each run received, in the order they started
     */
    private function runInputs(Workflow $workflow): array
    {
        return Execution::query()->where('workflow_id', $workflow->id)->orderBy('id')->pluck('input')->all();
    }

    public function test_each_new_file_starts_a_run_oldest_first_after_a_first_check_that_only_notes_what_is_there(): void
    {
        $this->storageAnswers([
            $this->listing(['incoming/a.csv' => 1]),
            $this->listing(['incoming/' => 1, 'incoming/a.csv' => 1, 'incoming/b.csv' => 3, 'incoming/c.csv' => 2]),
            $this->listing(['incoming/b.csv' => 3, 'incoming/c.csv' => 2]),
        ]);
        $workflow = $this->publishWith(['prefix' => '/incoming/']);

        $this->poll($workflow);
        $this->assertSame([], $this->runInputs($workflow));
        $this->assertStringContainsString('prefix=incoming%2F', $this->sent[0]);

        $this->poll($workflow);
        $this->assertSame(['incoming/c.csv', 'incoming/b.csv'], array_column($this->runInputs($workflow), 'key'), 'folder markers are left out');
        $this->assertSame([
            'bucket' => 'inbox',
            'key' => 'incoming/c.csv',
            'name' => 'c.csv',
            'size' => 20,
            'last_modified' => '2026-12-02T09:30:00+00:00',
        ], $this->runInputs($workflow)[0]);

        $this->poll($workflow);
        $this->assertCount(2, $this->runInputs($workflow), 'files seen before start nothing again');
    }

    public function test_a_file_uploaded_again_at_the_same_key_starts_a_run_again(): void
    {
        $this->storageAnswers([$this->listing(['report.csv' => 1]), $this->listing(['report.csv' => 2])]);
        $workflow = $this->publishWith();

        $this->poll($workflow);
        $this->poll($workflow);

        $this->assertSame(['2026-12-02T09:30:00+00:00'], array_column($this->runInputs($workflow), 'last_modified'));
    }

    public function test_a_listing_that_spans_pages_is_read_to_the_end(): void
    {
        $this->storageAnswers([
            $this->listing(['a.csv' => 1]),
            $this->listing(['a.csv' => 1], next: 'page-2'),
            $this->listing(['z.csv' => 2]),
        ]);
        $workflow = $this->publishWith();

        $this->poll($workflow);
        $this->poll($workflow);

        $this->assertSame(['z.csv'], array_column($this->runInputs($workflow), 'key'));
        $this->assertStringContainsString('continuation-token=page-2', $this->sent[2]);
    }

    public function test_a_check_the_storage_refuses_is_noted_on_the_trigger_and_starts_nothing(): void
    {
        $this->storageAnswers([fn (CommandInterface $command) => new S3Exception('Access Denied', $command, [
            'code' => 'AccessDenied', 'message' => 'Access Denied', 'response' => new Response(403),
        ])]);
        $workflow = $this->publishWith();

        $trigger = $this->poll($workflow);

        $this->assertSame('The storage service answered 403 AccessDenied: Access Denied', $trigger->state['error']);
        $this->assertSame([], $this->runInputs($workflow));
    }

    public function test_a_listing_too_long_to_read_fails_the_check_instead_of_missing_files(): void
    {
        $page = fn (int $number) => $this->listing(array_fill_keys(array_map(fn (int $i) => "p{$number}/{$i}.csv", range(1, 1000)), 1), next: "page-{$number}");
        $this->storageAnswers(array_map($page, range(1, 6)));
        $workflow = $this->publishWith();

        $trigger = $this->poll($workflow);

        $this->assertSame(__('nodes.s3_trigger.too_many_files', ['max' => '5,000']), $trigger->state['error']);
        $this->assertNull($trigger->state['memory'] ?? null, 'nothing is remembered, so no file is passed over');
    }

    public function test_a_bucket_name_that_is_not_one_is_refused_without_asking_the_storage(): void
    {
        $this->storageAnswers([]);
        $workflow = $this->publishWith(['bucket' => 'Not A Bucket']);

        $trigger = $this->poll($workflow);

        $this->assertSame(__('nodes.s3_upload.not_a_bucket_name', ['bucket' => 'Not A Bucket']), $trigger->state['error']);
        $this->assertSame([], $this->sent);
    }

    public function test_check_now_shows_the_newest_files_and_starts_nothing(): void
    {
        $user = User::factory()->memberOf($this->workspace, WorkspaceRole::Editor)->create();
        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(['new' => ['core.s3_trigger', $this->config()]])]);
        $this->storageAnswers([$this->listing(['a.csv' => 1, 'b.csv' => 4, 'c.csv' => 3, 'd.csv' => 2])]);

        $this->openEditor($user, $workflow, 'new');
        $this->post($this->editorRoute('nodes.check', $workflow, ['node' => 'new']))->assertRedirect($this->editorUrl($workflow, 'new'));
        $check = $this->flashed('triggerCheck.result');

        $this->assertSame(4, $check['total']);
        $this->assertSame(['b.csv', 'c.csv', 'd.csv'], array_column($check['events'], 'key'));
        $this->assertNull($check['warning']);
        $this->assertSame(0, Execution::query()->count());
    }

    public function test_an_empty_listing_says_so_on_check_now(): void
    {
        $this->storageAnswers([$this->listing([])]);

        $check = app(S3Trigger::class)->preview($this->config(), $this->workspace);

        $this->assertSame(0, $check['total']);
        $this->assertSame(__('nodes.s3_trigger.nothing_listed'), $check['warning']);
    }
}
