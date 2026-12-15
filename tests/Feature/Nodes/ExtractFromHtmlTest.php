<?php

namespace Tests\Feature\Nodes;

use App\Engine\Graph\GraphValidator;
use App\Engine\Graph\WorkflowGraph;
use App\Enums\ExecutionStatus;
use App\Models\Workflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class ExtractFromHtmlTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    private const SHOP = <<<'HTML'
        <!doctype html>
        <html><head><title>Shop</title></head><body>
          <h1>  Lamps &amp;
            Lights </h1>
          <div class="product" data-id="7">
            <a href="/p/7">Desk&nbsp;lamp</a> <span class="price">$20</span>
            <ul><li>brass</li><li>LED</li></ul>
          </div>
          <div class="product" data-id="8">
            <a href="https://other.example/p/8">Floor lamp</a>
          </div>
        </body></html>
        HTML;

    /**
     * @param  array<string, mixed>  $config
     */
    private function extracting(array $config): Workflow
    {
        return $this->publishedWorkflow($this->graph(
            ['start' => ['core.webhook_trigger', ['method' => 'POST', 'verification' => 'none']], 'extract' => ['core.extract_html', ['html' => '{{ trigger.body.html }}', ...$config]]],
            ['start->extract'],
        ));
    }

    public function test_repeat_for_each_gives_one_item_per_match_with_its_fields_read_inside_it(): void
    {
        $workflow = $this->extracting([
            'each' => '.product',
            'base_url' => 'https://example.com/shop/',
            'fields' => [
                ['name' => 'id', 'selector' => '', 'read' => 'attribute', 'attribute' => 'data-id'],
                ['name' => 'name', 'selector' => 'a', 'read' => 'text'],
                ['name' => 'url', 'selector' => 'a', 'read' => 'attribute', 'attribute' => 'href'],
                ['name' => 'price', 'selector' => '.price', 'read' => 'text'],
                ['name' => 'tags', 'selector' => 'li', 'read' => 'text', 'all' => true],
            ],
        ]);

        $execution = $this->runWorkflow($workflow, ['body' => ['html' => self::SHOP]]);
        $output = $this->stepFor($execution, 'extract')->output;

        $this->assertSame([
            ['id' => '7', 'name' => 'Desk lamp', 'url' => 'https://example.com/p/7', 'price' => '$20', 'tags' => ['brass', 'LED']],
            ['id' => '8', 'name' => 'Floor lamp', 'url' => 'https://other.example/p/8', 'price' => null, 'tags' => []],
        ], $output['items']);
        $this->assertSame(2, $output['count']);
        $this->assertSame('Lamps & Lights Desk lamp $20 brassLED Floor lamp', $output['text']);
    }

    public function test_without_repeat_for_each_it_reads_the_page_once_and_leaves_links_as_they_are_with_no_base_url(): void
    {
        $workflow = $this->extracting(['fields' => [
            ['name' => 'title', 'selector' => 'h1'],
            ['name' => 'first_link', 'selector' => '.product a', 'read' => 'attribute', 'attribute' => 'href'],
            ['name' => 'tags', 'selector' => 'ul', 'read' => 'html'],
            ['name' => 'price', 'selector' => '.price', 'read' => 'outer_html'],
            ['name' => 'missing', 'selector' => '.sold-out'],
        ]]);

        $execution = $this->runWorkflow($workflow, ['body' => ['html' => self::SHOP]]);

        $this->assertSame([
            'title' => 'Lamps & Lights',
            'first_link' => '/p/7',
            'tags' => '<li>brass</li><li>LED</li>',
            'price' => '<span class="price">$20</span>',
            'missing' => null,
        ], $this->stepFor($execution, 'extract')->output['data']);
    }

    public function test_it_fails_when_the_html_is_not_text(): void
    {
        $execution = $this->runWorkflow($this->extracting(['fields' => [['name' => 'title', 'selector' => 'h1']]]), ['body' => ['html' => ['not' => 'html']]]);

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertSame('The HTML is an object, not text.', $execution->error['message']);
    }

    public function test_publishing_refuses_a_selector_that_is_not_valid_css(): void
    {
        $problems = app(GraphValidator::class)->validate(WorkflowGraph::fromArray($this->graph(
            ['start' => 'core.manual_trigger', 'extract' => ['core.extract_html', ['html' => '<p></p>', 'each' => 'div[', 'fields' => [['name' => 'title', 'selector' => 'h1 >']]]]],
            ['start->extract'],
        )));

        $this->assertContains('Node "extract": the selector div[ to repeat for is not a valid CSS selector.', $problems);
        $this->assertContains('Node "extract": the selector h1 > of the field title is not a valid CSS selector.', $problems);
    }
}
