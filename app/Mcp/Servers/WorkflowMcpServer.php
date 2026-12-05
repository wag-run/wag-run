<?php

namespace App\Mcp\Servers;

use App\Engine\Nodes\Triggers\McpServerTrigger;
use App\Mcp\Published\PublishedPrompt;
use App\Mcp\Published\PublishedResource;
use App\Mcp\Published\PublishedResourceTemplate;
use App\Mcp\Published\PublishedSkill;
use App\Mcp\Published\PublishedTool;
use App\Models\User;
use App\Models\WorkflowTrigger;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Contracts\Transport;

/**
 * The MCP server a workflow publishes through its MCP server trigger. What
 * it offers is read from the trigger's settings in the published version
 * on every request, so publishing again changes it for every client.
 *
 * Listing what the server offers, and getting a prompt, starts no run.
 * Calling a tool, or reading a resource the workflow answers, does.
 */
class WorkflowMcpServer extends Server
{
    /**
     * Enough for everything a trigger can list of one kind, so a client
     * that never asks for a second page still sees all of it.
     */
    public int $defaultPaginationLength = 50;

    /**
     * @param  User|null  $caller  the signed-in member, when the server asks people to sign in
     */
    public function __construct(Transport $transport, protected WorkflowTrigger $trigger, protected ?User $caller = null)
    {
        parent::__construct($transport);
    }

    protected function boot(): void
    {
        $config = $this->trigger->config();

        $this->name = (string) ($config['server_name'] ?? $this->trigger->workflow->name);
        $this->version = '1.'.($this->trigger->workflow->publishedVersion->number ?? 0).'.0';
        $this->instructions = trim((string) ($config['instructions'] ?? ''));

        $this->tools = array_values(array_map(
            fn (array $tool) => new PublishedTool($this->trigger, $tool, $this->caller),
            McpServerTrigger::tools($config),
        ));

        $this->resources = array_values(array_map(
            fn (array $resource) => McpServerTrigger::uriVariables($resource['uri']) === []
                ? new PublishedResource($this->trigger, $resource, $this->caller)
                : new PublishedResourceTemplate($this->trigger, $resource, $this->caller),
            McpServerTrigger::resources($config),
        ));

        $this->prompts = array_values(array_map(
            fn (array $prompt) => new PublishedPrompt($prompt),
            McpServerTrigger::prompts($config),
        ));

        $this->skills = array_values(array_map(
            fn (array $skill) => new PublishedSkill($skill),
            McpServerTrigger::skills($config),
        ));
    }
}
