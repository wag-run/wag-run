<?php

namespace App\Mcp\Published;

use App\Engine\Nodes\Triggers\McpServerTrigger;
use App\Models\User;
use App\Models\WorkflowTrigger;
use App\Services\McpServerCalls;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Resource;

/**
 * One resource of a workflow's MCP server, as its trigger describes it.
 * One with fixed text is answered as is. One the workflow answers runs the
 * workflow for every read, with the address read and the values in it.
 *
 * @phpstan-type ResourceSettings array{name: string, uri: string, description: string, mime_type: string, source: string, text: string}
 */
class PublishedResource extends Resource
{
    /**
     * @param  ResourceSettings  $resource  one of {@see McpServerTrigger::resources()}
     */
    public function __construct(protected WorkflowTrigger $trigger, protected array $resource, protected ?User $caller)
    {
        $this->name = $resource['name'];
        $this->title = $resource['name'];
        $this->description = $resource['description'];
        $this->uri = $resource['uri'];
        $this->mimeType = $resource['mime_type'];
    }

    public function description(): string
    {
        return $this->description;
    }

    public function handle(Request $request, McpServerCalls $calls): Response
    {
        if ($this->resource['source'] === 'text') {
            return Response::text($this->resource['text']);
        }

        $result = $calls->call(
            $this->trigger,
            'resource',
            $this->resource['name'],
            array_filter($request->all(), fn (string $key) => in_array($key, McpServerTrigger::uriVariables($this->resource['uri']), true), ARRAY_FILTER_USE_KEY),
            $request->uri() ?? $this->resource['uri'],
            $this->caller,
        );
        $text = is_string($result['content']) ? $result['content'] : (string) json_encode($result['content']);

        return $result['is_error'] ? Response::error($text) : Response::text($text);
    }
}
