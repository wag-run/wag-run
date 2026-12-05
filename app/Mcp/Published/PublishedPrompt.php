<?php

namespace App\Mcp\Published;

use App\Engine\Nodes\Triggers\McpServerTrigger;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

/**
 * One prompt of a workflow's MCP server, as its trigger describes it: a
 * message a person picks in their client, such as a slash command. Each
 * {argument} in it is replaced with what the person typed for it, and any
 * other text is left as it is. No run starts.
 *
 * @phpstan-type PromptSettings array{name: string, description: string, arguments: list<array{name: string, description: string, required: bool}>, message: string}
 */
class PublishedPrompt extends Prompt
{
    /**
     * @param  PromptSettings  $prompt  one of {@see McpServerTrigger::prompts()}
     */
    public function __construct(protected array $prompt)
    {
        $this->name = $prompt['name'];
        $this->title = $prompt['name'];
        $this->description = $prompt['description'];
    }

    public function description(): string
    {
        return $this->description;
    }

    /**
     * @return array<int, Argument>
     */
    public function arguments(): array
    {
        return array_map(fn (array $argument) => new Argument($argument['name'], $argument['description'], $argument['required']), $this->prompt['arguments']);
    }

    public function handle(Request $request): Response
    {
        $rules = [];

        foreach ($this->prompt['arguments'] as $argument) {
            $rules[$argument['name']] = [$argument['required'] ? 'required' : 'nullable', 'string'];
        }

        $request->validate($rules);

        $replacements = [];

        foreach ($this->prompt['arguments'] as $argument) {
            $replacements['{'.$argument['name'].'}'] = (string) ($request->get($argument['name']) ?? '');
        }

        return Response::text(strtr($this->prompt['message'], $replacements));
    }
}
