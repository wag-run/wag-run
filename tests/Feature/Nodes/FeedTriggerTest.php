<?php

namespace Tests\Feature\Nodes;

use App\Engine\Nodes\Triggers\FeedTrigger;
use App\Enums\ValueType;
use App\Enums\WorkspaceRole;
use App\Jobs\PollTrigger;
use App\Models\Credential;
use App\Models\Execution;
use App\Models\Secret;
use App\Models\StoreEntry;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTrigger;
use App\Models\Workspace;
use App\Services\DataStore;
use App\Services\Workflows;
use App\Support\HostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use RuntimeException;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class FeedTriggerTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->workspace = Workspace::factory()->create();

        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return str_ends_with($host, '.example.com') || str_ends_with($host, '.example.net') ? ['93.184.215.14'] : parent::resolve($host);
            }
        });
    }

    /**
     * An RSS 2.0 feed of these items, newest first, as feeds list them.
     *
     * @param  list<array{0: string, 1: string}>  $items  each item's guid and title
     */
    private function rss(array $items): string
    {
        $entries = implode('', array_map(fn (array $item) => "<item><guid>{$item[0]}</guid><title>{$item[1]}</title><link>https://blog.example.com/{$item[0]}</link>"
            .'<description>&lt;p&gt;Hello &amp;amp; welcome&lt;/p&gt;</description><dc:creator>Ada</dc:creator><pubDate>Tue, 01 Dec 2026 09:30:00 GMT</pubDate></item>', $items));

        return '<?xml version="1.0"?><rss version="2.0" xmlns:dc="http://purl.org/dc/elements/1.1/"><channel><title>Blog</title>'.$entries.'</channel></rss>';
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function publishWith(array $config): Workflow
    {
        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(['new' => ['core.feed_trigger', $config]])]);
        app(Workflows::class)->publish($workflow);

        return $workflow;
    }

    private function poll(Workflow $workflow): void
    {
        PollTrigger::dispatchSync(WorkflowTrigger::query()->where('workflow_id', $workflow->id)->sole()->id);
    }

    /**
     * @return list<array<string, mixed>> what each run received, in the order they started
     */
    private function runInputs(Workflow $workflow): array
    {
        return Execution::query()->where('workflow_id', $workflow->id)->orderBy('id')->pluck('input')->all();
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{total: int, skipped: int, events: list<array<string, mixed>>, warning: string|null}
     */
    private function preview(array $config): array
    {
        return app(FeedTrigger::class)->preview($config, $this->workspace);
    }

    public function test_each_new_feed_entry_starts_a_run_oldest_first_after_a_first_check_that_only_notes_what_is_there(): void
    {
        Http::fake(['blog.example.com/feed.xml' => Http::sequence()
            ->push($this->rss([['p1', 'First']]))
            ->push($this->rss([['p3', 'Third'], ['p2', 'Second'], ['p1', 'First']]))
            ->push($this->rss([['p3', 'Third'], ['p2', 'Second']]))]);

        $workflow = $this->publishWith(['url' => 'https://blog.example.com/feed.xml']);

        $this->poll($workflow);
        $this->assertSame([], $this->runInputs($workflow));

        $this->poll($workflow);
        $this->assertSame(['p2', 'p3'], array_column($this->runInputs($workflow), 'id'));
        $this->assertSame([
            'id' => 'p2',
            'title' => 'Second',
            'link' => 'https://blog.example.com/p2',
            'summary' => 'Hello & welcome',
            'author' => 'Ada',
            'published_at' => '2026-12-01T09:30:00+00:00',
        ], $this->runInputs($workflow)[0]);

        $this->poll($workflow);
        $this->assertCount(2, $this->runInputs($workflow), 'entries seen before start nothing again');
    }

    public function test_atom_and_rss_0_91_feeds_are_read_but_one_that_declares_entities_is_refused(): void
    {
        Http::fake([
            'news.example.com/atom' => Http::response('<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom"><entry><id>tag:news,1</id><title>Launch</title>'
                .'<link rel="replies" href="https://news.example.com/1#comments"/><link href="https://news.example.com/1"/><author><name>Grace</name></author><updated>2026-12-02T10:00:00Z</updated></entry></feed>'),
            'old.example.com/rss' => Http::response('<?xml version="1.0"?><!DOCTYPE rss PUBLIC "-//Netscape Communications//DTD RSS 0.91//EN" "http://my.netscape.com/publish/formats/rss-0.91.dtd">'
                .'<rss version="0.91"><channel><item><title>Old post</title><link>https://old.example.com/1</link></item></channel></rss>'),
            'evil.example.com/rss' => Http::response('<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY a "aaaaaaaaaa">]><rss version="2.0"><channel><item><guid>&a;</guid></item></channel></rss>'),
        ]);

        $atom = $this->preview(['url' => 'https://news.example.com/atom'])['events'][0];
        $this->assertSame(['tag:news,1', 'Launch', 'https://news.example.com/1', 'Grace', '2026-12-02T10:00:00+00:00'], [$atom['id'], $atom['title'], $atom['link'], $atom['author'], $atom['published_at']]);

        $this->assertSame('https://old.example.com/1', $this->preview(['url' => 'https://old.example.com/rss'])['events'][0]['id'], 'an item with no guid is known by its link');

        $this->expectExceptionObject(new RuntimeException(__('nodes.feed_trigger.declares_entities')));
        $this->preview(['url' => 'https://evil.example.com/rss']);
    }

    public function test_a_json_list_is_found_by_its_list_and_item_id_paths_in_the_order_the_api_lists_it(): void
    {
        Http::fake(['api.example.com/events' => Http::sequence()
            ->push(['data' => ['events' => [['ref' => ['id' => 1]]]]])
            ->push(['data' => ['events' => [['ref' => ['id' => 1]], ['ref' => ['id' => 2]], ['ref' => ['id' => 3]]]]])]);

        $workflow = $this->publishWith(['url' => 'https://api.example.com/events', 'format' => 'json', 'list_path' => 'data.events', 'id_path' => 'ref.id', 'newest_first' => false]);
        $this->poll($workflow);
        $this->poll($workflow);

        $this->assertSame([
            ['id' => '2', 'item' => ['ref' => ['id' => 2]]],
            ['id' => '3', 'item' => ['ref' => ['id' => 3]]],
        ], $this->runInputs($workflow));
    }

    public function test_a_store_value_that_points_the_trigger_at_another_feed_starts_no_runs_for_what_is_in_it(): void
    {
        $entry = StoreEntry::factory()->for($this->workspace)->type(ValueType::String)->holding('a')->create(['key' => 'blog']);

        Http::fake([
            'a.example.com/feed' => Http::response($this->rss([['a1', 'A']])),
            'b.example.com/feed' => Http::sequence()
                ->push($this->rss([['b2', 'B2'], ['b1', 'B1']]))
                ->push($this->rss([['b3', 'B3'], ['b2', 'B2'], ['b1', 'B1']])),
        ]);

        $workflow = $this->publishWith(['url' => 'https://{{ store.blog }}.example.com/feed']);
        $this->poll($workflow);

        app(DataStore::class)->put($entry, 'b');
        $this->poll($workflow);
        $this->assertSame([], $this->runInputs($workflow), 'the other feed\'s entries were already there');

        $this->poll($workflow);
        $this->assertSame(['b3'], array_column($this->runInputs($workflow), 'id'));
    }

    public function test_the_authentication_and_headers_reach_only_the_feeds_own_host(): void
    {
        Secret::factory()->for($this->workspace)->create(['key' => 'feed_key', 'value' => 'k-123']);
        Credential::factory()->for($this->workspace)->create([
            'id' => $this->settingId('feed'), 'description' => 'feed', 'type' => 'api_token',
            'config' => ['header' => 'Authorization', 'prefix' => 'Bearer', 'token' => 'secret-token'],
        ]);

        Http::fake([
            'private.example.com/feed' => Http::response('', 302, ['Location' => 'https://cdn.example.net/feed']),
            'cdn.example.net/feed' => Http::response($this->rss([['p1', 'First']])),
        ]);

        $this->preview(['url' => 'https://private.example.com/feed', 'credential' => $this->settingId('feed'), 'headers' => ['X-Key' => '{{ secrets.feed_key }}']]);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://private.example.com/feed'
            && $request->header('Authorization') === ['Bearer secret-token'] && $request->header('X-Key') === ['k-123']);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://cdn.example.net/feed'
            && ! $request->hasHeader('Authorization') && ! $request->hasHeader('X-Key'));
    }

    public function test_an_internal_address_is_refused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not on this workspace\'s internal-address allowlist');

        $this->preview(['url' => 'http://127.0.0.1/feed.xml']);
    }

    public function test_its_settings_can_read_the_data_store_and_secrets_but_not_run_data(): void
    {
        StoreEntry::factory()->for($this->workspace)->type(ValueType::String)->holding('feed.xml')->create(['key' => 'path']);
        $this->publishWith(['url' => 'https://blog.example.com/{{ store.path }}', 'headers' => ['X-Key' => '{{ secrets.feed_key }}']]);

        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(['new' => ['core.feed_trigger', ['url' => 'https://blog.example.com/{{ trigger.id }}']]])]);

        try {
            app(Workflows::class)->publish($workflow);
            $this->fail('Publishing should have been refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString(__('nodes.feed_trigger.only_store_and_secrets'), implode(' ', $e->errors()['graph']));
        }
    }

    public function test_check_now_shows_the_newest_items_and_what_would_be_skipped_and_starts_nothing(): void
    {
        $user = User::factory()->memberOf($this->workspace, WorkspaceRole::Editor)->create();
        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(['new' => ['core.feed_trigger', []]])]);
        Http::fake(['api.example.com/posts' => Http::response(['posts' => [['id' => 4], ['title' => 'No ID'], ['id' => 3], ['id' => 2], ['id' => 1]]])]);

        $check = Livewire::actingAs($user)->test('pages::workflows.edit', ['workspace' => $this->workspace, 'workflow' => $workflow])
            ->call('selectNode', 'new')
            ->set('form.url', 'https://api.example.com/posts')
            ->set('form.format', 'json')
            ->set('form.list_path', 'posts')
            ->call('checkTrigger')
            ->get('triggerCheck');

        $this->assertSame(5, $check['total']);
        $this->assertSame(['4', '3', '2'], array_column($check['events'], 'id'));
        $this->assertSame('1 of 5 items has no value at id and would be skipped.', $check['warning']);
        $this->assertSame(0, Execution::query()->count());
    }
}
