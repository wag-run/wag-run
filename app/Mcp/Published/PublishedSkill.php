<?php

namespace App\Mcp\Published;

use App\Engine\Nodes\Triggers\McpServerTrigger;
use Laravel\Mcp\Server\Skill;

/**
 * One skill of a workflow's MCP server: instructions an assistant loads
 * when it needs them. Unlike the app's own skills, which are folders of
 * files, it is one SKILL.md written from the trigger's settings.
 */
class PublishedSkill extends Skill
{
    /**
     * @param  array{name: string, description: string, instructions: string}  $skill  one of {@see McpServerTrigger::skills()}
     */
    public function __construct(protected array $skill) {}

    public function path(): string
    {
        return 'skills/'.$this->skill['name'];
    }

    public function frontmatter(): array
    {
        return ['name' => $this->skill['name'], 'description' => $this->skill['description']];
    }

    public function files(): array
    {
        return ['SKILL.md'];
    }

    public function read(string $file): string
    {
        return "---\nname: {$this->skill['name']}\ndescription: ".json_encode($this->skill['description'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n---\n\n{$this->skill['instructions']}\n";
    }
}
