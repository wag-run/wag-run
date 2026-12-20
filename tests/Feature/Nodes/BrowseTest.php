<?php

namespace Tests\Feature\Nodes;

use App\Engine\Graph\GraphValidator;
use App\Engine\Graph\WorkflowGraph;
use App\Enums\ExecutionStatus;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Services\Browser;
use App\Support\AddressAllowlist;
use App\Support\HostResolver;
use App\Support\NetworkGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process as ProcessFacade;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class BrowseTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    /**
     * The pages a fake browser ends on, and the jobs it was given.
     *
     * @var array<string, mixed>
     */
    private array $page = [];

    /** @var list<array<string, mixed>> */
    private array $jobs = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return ['shop.example.com' => ['93.184.215.14'], 'admin.internal' => ['10.0.0.5']][$host] ?? [];
            }
        });
    }

    private function fakeBrowser(array $page): void
    {
        $this->page = $page;
        $test = $this;

        $this->app->instance(Browser::class, new class($test) extends Browser
        {
            public function __construct(private BrowseTest $test) {}

            public function run(Workspace $workspace, string $url, array $steps, int $timeoutSeconds, bool $screenshot): array
            {
                return $this->test->answer(compact('url', 'steps', 'timeoutSeconds', 'screenshot'));
            }
        });
    }

    /**
     * @param  array<string, mixed>  $job
     * @return array<string, mixed>
     */
    public function answer(array $job): array
    {
        $this->jobs[] = $job;

        return $this->page;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function browsing(array $config, ?Workspace $workspace = null): Workflow
    {
        return $this->publishedWorkflow($this->graph(
            ['start' => ['core.webhook_trigger', ['method' => 'POST', 'verification' => 'none']], 'browse' => ['core.browse', ['url' => 'https://shop.example.com/', ...$config]]],
            ['start->browse'],
        ), $workspace);
    }

    public function test_it_runs_the_steps_and_extracts_from_the_page_it_ends_on_with_links_made_absolute_against_it(): void
    {
        $this->fakeBrowser(['ok' => true, 'url' => 'https://shop.example.com/search?q=lamp', 'title' => 'Results', 'screenshot' => base64_encode('png bytes'),
            'html' => '<div class="product"><a href="/p/7">Desk lamp</a></div><div class="product"><a href="p/8">Floor lamp</a></div>']);

        $workflow = $this->browsing([
            'steps' => [
                ['action' => 'type', 'selector' => '#q', 'text' => '{{ trigger.body.query }}', 'key' => 'left out'],
                ['action' => 'press', 'key' => 'Enter'],
                ['action' => 'wait', 'seconds' => '2'],
            ],
            'each' => '.product',
            'fields' => [['name' => 'name', 'selector' => 'a'], ['name' => 'url', 'selector' => 'a', 'read' => 'attribute', 'attribute' => 'href']],
            'screenshot' => true,
            'timeout' => 1000,
        ]);

        $execution = $this->runWorkflow($workflow, ['body' => ['query' => 'lamp']]);
        $output = $this->stepFor($execution, 'browse')->output;

        $this->assertSame([[
            'url' => 'https://shop.example.com/',
            'steps' => [['action' => 'type', 'selector' => '#q', 'text' => 'lamp'], ['action' => 'press', 'key' => 'Enter'], ['action' => 'wait', 'seconds' => 2.0]],
            'timeoutSeconds' => 300,
            'screenshot' => true,
        ]], $this->jobs);
        $this->assertSame([
            ['name' => 'Desk lamp', 'url' => 'https://shop.example.com/p/7'],
            ['name' => 'Floor lamp', 'url' => 'https://shop.example.com/p/8'],
        ], $output['items']);
        $this->assertSame(['https://shop.example.com/search?q=lamp', 'Results', 2, 'screenshot.png'], [$output['url'], $output['title'], $output['count'], $output['screenshot']['name']]);
    }

    public function test_a_failed_step_fails_the_run_with_its_number_and_keeps_the_screenshot(): void
    {
        $this->fakeBrowser(['ok' => false, 'step' => 2, 'error' => 'Nothing matching .next appeared in time.', 'url' => 'https://shop.example.com/', 'title' => 'Shop', 'screenshot' => base64_encode('png')]);

        $execution = $this->runWorkflow($this->browsing(['steps' => [['action' => 'wait', 'seconds' => 1], ['action' => 'click', 'selector' => '.next']], 'screenshot' => true]));

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertSame('Step 2 (Click): Nothing matching .next appeared in time.', $execution->error['message']);
        $this->assertSame('screenshot.png', $this->stepFor($execution, 'browse')->output['screenshot']['name']);
    }

    public function test_an_internal_address_is_refused_before_the_browser_starts_unless_it_is_on_the_allowlist(): void
    {
        $this->fakeBrowser(['ok' => true, 'url' => 'https://admin.internal/', 'title' => 'Admin', 'html' => '<h1>Admin</h1>']);
        $config = ['url' => 'https://admin.internal/', 'fields' => [['name' => 'title', 'selector' => 'h1']]];

        $refused = $this->runWorkflow($this->browsing($config));
        $allowed = $this->runWorkflow($this->browsing($config, Workspace::factory()->create(['internal_allowlist' => ['admin.internal']])));

        $this->assertSame(ExecutionStatus::Failed, $refused->status);
        $this->assertStringContainsString('internal', $refused->error['message']);
        $this->assertCount(1, $this->jobs);
        $this->assertSame(['title' => 'Admin'], $this->stepFor($allowed, 'browse')->output['data']);
    }

    public function test_it_fails_without_retrying_when_no_browser_is_set_up(): void
    {
        config(['workflows.browser.endpoint' => null, 'workflows.browser.executable' => null]);
        $this->app->instance(Browser::class, new class extends Browser
        {
            public function source(): ?array
            {
                return null;
            }
        });

        $execution = $this->runWorkflow($this->browsing([]));

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertStringStartsWith('No browser is set up for the Browse node.', $execution->error['message']);
        $this->assertSame(1, $execution->steps()->where('node_id', 'browse')->count());
    }

    public function test_it_says_when_the_driver_is_not_installed_and_names_nodes_error_when_node_fails(): void
    {
        $this->app->instance(Browser::class, new class extends Browser
        {
            public function source(): ?array
            {
                return ['executable' => '/usr/bin/chromium'];
            }

            protected function driverInstalled(): bool
            {
                return false;
            }
        });

        $execution = $this->runWorkflow($this->browsing([]));

        $this->assertSame(__('nodes.browse.no_driver'), $execution->error['message']);

        $this->app->forgetInstance(Browser::class);
        config(['workflows.browser.executable' => '/usr/bin/chromium']);
        ProcessFacade::fake(['*' => ProcessFacade::result(errorOutput: "node:internal/modules/esm/resolve:989\n  throw error;\n  ^\n\nTypeError: Cannot read properties of undefined (reading 'goto')\n    at main (browse.mjs:12:3)\n", exitCode: 1)]);

        $execution = $this->runWorkflow($this->browsing([]));

        $this->assertSame(__('nodes.browse.browser_failed', ['message' => "TypeError: Cannot read properties of undefined (reading 'goto')"]), $execution->error['message']);
    }

    public function test_publishing_refuses_a_step_missing_what_it_needs_and_an_invalid_field_selector(): void
    {
        $problems = app(GraphValidator::class)->validate(WorkflowGraph::fromArray($this->graph(
            ['start' => 'core.manual_trigger', 'browse' => ['core.browse', ['url' => 'https://shop.example.com/', 'steps' => [
                ['action' => 'click', 'selector' => ''], ['action' => 'press'], ['action' => 'scroll'],
            ], 'fields' => [['name' => 'title', 'selector' => 'h1 >']]]]],
            ['start->browse'],
        )));

        $this->assertContains('Node "browse": step 1 needs a CSS selector.', $problems);
        $this->assertContains('Node "browse": step 2 needs a key to press, such as Enter.', $problems);
        $this->assertContains('Node "browse": the selector h1 > of the field title is not a valid CSS selector.', $problems);
        $this->assertCount(3, array_filter($problems, fn (string $problem) => str_starts_with($problem, 'Node "browse"')));
    }

    public function test_the_browser_proxy_is_given_every_range_the_http_call_treats_as_internal(): void
    {
        foreach (['10.1.2.3', '172.20.0.1', '192.168.1.1', 'fd00::1', '127.0.0.1', '169.254.169.254', '::1', '100.64.0.1', '0.0.0.0'] as $ip) {
            $this->assertTrue(NetworkGuard::isInternal($ip), $ip);
            $this->assertNotEmpty(array_filter(NetworkGuard::internalRanges(), fn (string $range) => AddressAllowlist::ipMatches($ip, $range)), "No range covers {$ip}");
        }

        foreach (NetworkGuard::internalRanges() as $range) {
            $this->assertTrue(NetworkGuard::isInternal(explode('/', $range)[0]), $range);
        }
    }

    public function test_the_browser_proxy_lets_public_addresses_through_and_refuses_internal_ones_not_on_the_allowlist(): void
    {
        $script = <<<'JS'
            import { makeGuard } from './resources/browser/guard.mjs';
            const [ranges, allowlist, hosts] = JSON.parse(process.argv[1]);
            const answers = { 'shop.example.com': ['93.184.215.14'], 'rebind.example.com': ['93.184.215.16', '127.0.0.1'], 'admin.corp': ['10.0.0.5'] };
            const guard = makeGuard(ranges, allowlist, async (host) => (answers[host] ?? []).map((address) => ({ address })));
            const results = {};
            for (const host of hosts) {
                results[host] = await guard(host).then(() => 'allowed', () => 'refused');
            }
            process.stdout.write(JSON.stringify(results));
            JS;

        $hosts = ['35.211.122.109', '2606:2800:220:1::14', 'shop.example.com', '::ffff:5db8:d70e',
            '10.0.0.1', '127.0.0.1', '::1', '169.254.169.254', 'fd00::1', '::ffff:10.0.0.1', '::ffff:a00:1', '64:ff9b::5db8:d70e', '64:ff9b::a00:1', '64:ff9b:0:0:0:0:127.0.0.1', 'rebind.example.com', 'nowhere.example.com',
            'admin.corp', '10.9.1.1'];
        if ((new ExecutableFinder)->find((string) config('workflows.browser.node')) === null) {
            $this->markTestSkipped('Node is not installed.');
        }

        $process = new Process([(string) config('workflows.browser.node'), '--input-type=module', '-e', $script, (string) json_encode([NetworkGuard::internalRanges(), ['admin.corp', '10.9.0.0/16'], $hosts])], base_path());
        $process->mustRun();

        $this->assertSame([
            '35.211.122.109' => 'allowed', '2606:2800:220:1::14' => 'allowed', 'shop.example.com' => 'allowed', '::ffff:5db8:d70e' => 'allowed',
            '10.0.0.1' => 'refused', '127.0.0.1' => 'refused', '::1' => 'refused', '169.254.169.254' => 'refused', 'fd00::1' => 'refused',
            '::ffff:10.0.0.1' => 'refused', '::ffff:a00:1' => 'refused',
            '64:ff9b::5db8:d70e' => 'allowed', '64:ff9b::a00:1' => 'refused', '64:ff9b:0:0:0:0:127.0.0.1' => 'refused', 'rebind.example.com' => 'refused', 'nowhere.example.com' => 'refused',
            'admin.corp' => 'allowed', '10.9.1.1' => 'allowed',
        ], json_decode($process->getOutput(), true));
    }

    public function test_the_browser_proxy_refuses_cloud_metadata_whatever_the_allowlist_says(): void
    {
        $script = <<<'JS'
            import { makeGuard } from './resources/browser/guard.mjs';
            const [ranges, allowlist, metadata, hosts] = JSON.parse(process.argv[1]);
            const guard = makeGuard(ranges, allowlist, async () => [], metadata);
            const results = {};
            for (const host of hosts) {
                results[host] = await guard(host).then(() => 'allowed', () => 'refused');
            }
            process.stdout.write(JSON.stringify(results));
            JS;

        if ((new ExecutableFinder)->find((string) config('workflows.browser.node')) === null) {
            $this->markTestSkipped('Node is not installed.');
        }

        $hosts = ['169.254.169.254', '::ffff:a9fe:a9fe', '100.100.100.200', '169.254.1.1'];
        $process = new Process([(string) config('workflows.browser.node'), '--input-type=module', '-e', $script, (string) json_encode([NetworkGuard::internalRanges(), ['169.254.0.0/16', '100.64.0.0/10'], NetworkGuard::METADATA_RANGES, $hosts])], base_path());
        $process->mustRun();

        $this->assertSame([
            '169.254.169.254' => 'refused', '::ffff:a9fe:a9fe' => 'refused', '100.100.100.200' => 'refused', '169.254.1.1' => 'allowed',
        ], json_decode($process->getOutput(), true));
    }

    /**
     * Drives a real Chrome through the Node driver against a page served
     * here, where one is installed.
     */
    public function test_a_real_browser_clicks_types_and_chooses_through_a_page_and_its_proxy_refuses_internal_addresses(): void
    {
        if (app(Browser::class)->source() === null || ! is_dir(base_path('node_modules/puppeteer-core'))) {
            $this->markTestSkipped('No Chrome or Chromium, or puppeteer-core, is installed.');
        }

        $this->app->forgetInstance(HostResolver::class);
        $site = $this->serve([
            'index.html' => '<title>Shop</title><form action="/results.php"><input id="q" name="q"><select id="sort" name="sort"><option value="name">Name</option><option value="price">Price</option></select><button id="go">Search</button></form>'
                .'<div id="list"></div><script>setTimeout(() => document.getElementById("list").innerHTML = \'<a class="item" href="/p/1">Lamp</a>\', 300)</script>',
            'results.php' => '<title>Results</title><p class="query"><?= htmlspecialchars($_GET["q"]." by ".$_GET["sort"]) ?></p>',
            'webrtc.html' => '<title>WebRTC</title><p id="webrtc"></p><script>document.getElementById("webrtc").textContent = typeof RTCPeerConnection</script>',
        ]);

        try {
            $workspace = Workspace::factory()->create(['internal_allowlist' => ['127.0.0.1']]);
            $workflow = $this->browsing(['url' => "{$site['url']}/", 'steps' => [
                ['action' => 'wait_for', 'selector' => '.item'],
                ['action' => 'type', 'selector' => '#q', 'text' => 'brass'],
                ['action' => 'select', 'selector' => '#sort', 'value' => 'price'],
                ['action' => 'click', 'selector' => '#go'],
            ], 'fields' => [['name' => 'query', 'selector' => '.query']], 'timeout' => 60], $workspace);

            $execution = $this->runWorkflow($workflow);
            $output = $this->stepFor($execution, 'browse')->output;

            $this->assertSame(ExecutionStatus::Complete, $execution->status, json_encode($execution->error));
            $this->assertSame(['query' => 'brass by price'], $output['data']);
            $this->assertSame("{$site['url']}/results.php?q=brass&sort=price", $output['url']);

            // WebRTC sends UDP straight to an address, around the proxy, so pages don't get it.
            $webrtc = $this->runWorkflow($this->browsing(['url' => "{$site['url']}/webrtc.html", 'fields' => [['name' => 'webrtc', 'selector' => '#webrtc']]], $workspace));
            $this->assertSame(['webrtc' => 'undefined'], $this->stepFor($webrtc, 'browse')->output['data']);

            // A page on an allowed address that sends the browser to one that isn't.
            $redirecting = $this->browsing(['url' => "{$site['url']}/index.html", 'steps' => [['action' => 'go_to', 'url' => 'http://localhost:'.$site['port'].'/']]], $workspace);
            $refused = $this->runWorkflow($redirecting);

            $this->assertSame(ExecutionStatus::Failed, $refused->status);
            $this->assertStringContainsString('resolves to the internal address', $refused->error['message']);
        } finally {
            $site['process']->stop();
        }
    }

    /**
     * Serve files from a temporary folder with PHP's built-in server.
     *
     * @param  array<string, string>  $files
     * @return array{url: string, port: int, process: Process}
     */
    private function serve(array $files): array
    {
        $root = sys_get_temp_dir().'/wag-browse-'.bin2hex(random_bytes(4));
        mkdir($root);

        foreach ($files as $name => $contents) {
            file_put_contents("{$root}/{$name}", $contents);
        }

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) stream_socket_get_name($socket, false), strrpos((string) stream_socket_get_name($socket, false), ':') + 1);
        fclose($socket);

        $process = new Process([PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $root]);
        $process->start();
        usleep(300_000);

        return ['url' => "http://127.0.0.1:{$port}", 'port' => $port, 'process' => $process];
    }
}
