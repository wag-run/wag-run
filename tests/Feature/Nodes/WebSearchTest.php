<?php

namespace Tests\Feature\Nodes;

use App\Engine\Search\SearchProviders;
use App\Enums\ExecutionStatus;
use App\Models\Credential;
use App\Models\Execution;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class WebSearchTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    /**
     * @param  array<string, mixed>  $config
     */
    private function searchExecution(array $config, bool $withKey = true): Execution
    {
        $workspace = Workspace::factory()->create();

        if ($withKey) {
            Credential::factory()->for($workspace)->searchApiKey()->create(['id' => $this->settingId('search'), 'description' => 'search']);
            $config += ['credential' => $this->settingId('search')];
        }

        $workflow = $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'search' => ['core.web_search', ['query' => 'laravel {{ trigger.values.topic }}', ...$config]]],
            ['start->search'],
        ), $workspace);

        return $this->runWorkflow($workflow, ['values' => ['topic' => 'queues']]);
    }

    public function test_perplexity_posts_the_query_with_the_key_and_normalises_results(): void
    {
        Http::fake(['api.perplexity.ai/*' => Http::response(['results' => [
            ['title' => 'Queues', 'url' => 'https://laravel.com/docs/queues', 'snippet' => 'Run jobs later.', 'date' => '2026-01-01'],
        ]])]);

        $execution = $this->searchExecution(['provider' => 'perplexity', 'max_results' => 3]);

        $this->assertSame(ExecutionStatus::Complete, $execution->status);
        $this->assertSame([
            'results' => [['title' => 'Queues', 'url' => 'https://laravel.com/docs/queues', 'snippet' => 'Run jobs later.']],
            'count' => 1,
            'answer' => null,
        ], $this->stepFor($execution, 'search')->output);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.perplexity.ai/search'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer '.Credential::sole()->config['api_key'])
            && $request['query'] === 'laravel queues'
            && $request['max_results'] === 3);
    }

    public function test_brave_sends_the_subscription_token_and_normalises_results(): void
    {
        Http::fake(['api.search.brave.com/*' => Http::response(['web' => ['results' => [
            ['title' => 'Queues', 'url' => 'https://laravel.com/docs/queues', 'description' => 'Run <strong>jobs</strong> later.'],
        ]]])]);

        $execution = $this->searchExecution(['provider' => 'brave']);

        $this->assertSame([['title' => 'Queues', 'url' => 'https://laravel.com/docs/queues', 'snippet' => 'Run jobs later.']], $this->stepFor($execution, 'search')->output['results']);
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://api.search.brave.com/res/v1/web/search?')
            && $request->hasHeader('X-Subscription-Token', Credential::sole()->config['api_key'])
            && $request['q'] === 'laravel queues'
            && $request['count'] === 5);
    }

    public function test_tavily_returns_its_results_and_answer(): void
    {
        Http::fake(['api.tavily.com/*' => Http::response([
            'answer' => 'Queues run jobs in the background.',
            'results' => [['title' => 'Queues', 'url' => 'https://laravel.com/docs/queues', 'content' => 'Run jobs later.']],
        ])]);

        $execution = $this->searchExecution(['provider' => 'tavily']);

        $output = $this->stepFor($execution, 'search')->output;
        $this->assertSame('Queues run jobs in the background.', $output['answer']);
        $this->assertSame('Run jobs later.', $output['results'][0]['snippet']);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.tavily.com/search'
            && $request->hasHeader('Authorization', 'Bearer '.Credential::sole()->config['api_key'])
            && $request['include_answer'] === true);
    }

    public function test_duckduckgo_needs_no_key_and_maps_the_abstract_and_related_topics(): void
    {
        Http::fake(['api.duckduckgo.com/*' => Http::response(json_encode([
            'Heading' => 'Laravel',
            'AbstractText' => 'Laravel is a PHP framework.',
            'AbstractURL' => 'https://en.wikipedia.org/wiki/Laravel',
            'Answer' => '',
            'RelatedTopics' => [
                ['Text' => 'Lumen - A micro-framework.', 'FirstURL' => 'https://duckduckgo.com/Lumen'],
                ['Name' => 'Other uses', 'Topics' => [['Text' => 'Livewire - A library.', 'FirstURL' => 'https://duckduckgo.com/Livewire']]],
            ],
        ]), 200, ['Content-Type' => 'application/x-javascript'])]);

        $execution = $this->searchExecution(['provider' => 'duckduckgo', 'max_results' => 2], withKey: false);

        $output = $this->stepFor($execution, 'search')->output;
        $this->assertSame('Laravel is a PHP framework.', $output['answer']);
        $this->assertSame(['Laravel', 'Lumen'], array_column($output['results'], 'title'));
        $this->assertSame(2, $output['count']);
        Http::assertSent(fn (Request $request) => $request['q'] === 'laravel queues' && $request['format'] === 'json');
    }

    public function test_a_provider_that_needs_a_key_fails_without_one(): void
    {
        Http::fake();

        $execution = $this->searchExecution(['provider' => 'brave'], withKey: false);

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertSame('Brave Search needs a search API key. Choose one from this workspace\'s credentials.', $execution->error['message']);
        Http::assertNothingSent();
    }

    public function test_an_upstream_error_fails_the_step(): void
    {
        Http::fake(['api.tavily.com/*' => Http::response(['detail' => 'Unauthorized'], 401)]);

        $execution = $this->searchExecution(['provider' => 'tavily']);

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertSame('Tavily returned an error: HTTP 401.', $execution->error['message']);
    }

    public function test_every_provider_has_a_unique_key(): void
    {
        $this->assertSame(['duckduckgo', 'perplexity', 'brave', 'tavily'], array_keys(SearchProviders::options()));
    }
}
