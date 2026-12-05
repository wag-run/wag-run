<?php

namespace App\Mcp\Published;

use App\Engine\Nodes\Triggers\McpServerTrigger;
use App\Models\User;
use App\Models\WorkflowTrigger;
use App\Services\McpServerCalls;
use Illuminate\Support\Arr;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * One tool of a workflow's MCP server, as its trigger describes it. A call
 * is checked against the tool's arguments, then runs the workflow. A call
 * with missing or wrong arguments is answered with what is wrong, and
 * starts no run.
 *
 * @phpstan-type ToolSettings array{name: string, description: string, effect: string, arguments: list<array{name: string, type: string, description: string, required: bool}>}
 */
class PublishedTool extends Tool
{
    /**
     * @param  ToolSettings  $tool  one of {@see McpServerTrigger::tools()}
     */
    public function __construct(protected WorkflowTrigger $trigger, protected array $tool, protected ?User $caller)
    {
        $this->name = $tool['name'];
        $this->title = $tool['name'];
        $this->description = $tool['description'];
    }

    public function description(): string
    {
        return $this->description;
    }

    public function handle(Request $request, McpServerCalls $calls): Response|ResponseFactory
    {
        $rules = [];

        foreach ($this->tool['arguments'] as $argument) {
            $rules[$argument['name']] = [$argument['required'] ? 'required' : 'nullable', match ($argument['type']) {
                'number' => 'numeric',
                'integer' => 'integer',
                'boolean' => 'boolean',
                'array', 'object' => 'array',
                default => 'string',
            }];
        }

        $request->validate($rules);

        $result = $calls->call(
            $this->trigger,
            'tool',
            $this->tool['name'],
            Arr::only($request->all(), array_column($this->tool['arguments'], 'name')),
            caller: $this->caller,
        );
        $content = $result['content'];

        return match (true) {
            $result['is_error'] => Response::error(is_string($content) ? $content : (string) json_encode($content)),
            is_array($content) && $content !== [] && ! array_is_list($content) => Response::structured($content),
            is_string($content) => Response::text($content),
            default => Response::json($content),
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $properties = [];
        $required = [];

        foreach ($this->tool['arguments'] as $argument) {
            $properties[$argument['name']] = array_filter(['type' => $argument['type'], 'description' => $argument['description']]);

            if ($argument['required']) {
                $required[] = $argument['name'];
            }
        }

        return [
            'name' => $this->name,
            'title' => $this->title,
            'description' => $this->description,
            'inputSchema' => array_filter(['type' => 'object', 'properties' => (object) $properties, 'required' => $required]),
            'annotations' => [
                'title' => $this->title,
                'readOnlyHint' => $this->tool['effect'] === 'read',
                'destructiveHint' => $this->tool['effect'] === 'destructive',
            ],
        ];
    }
}
