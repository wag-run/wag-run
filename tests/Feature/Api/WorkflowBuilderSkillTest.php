<?php

namespace Tests\Feature\Api;

use App\Engine\Definitions\Field;
use App\Engine\Editor\WorkflowExport;
use App\Engine\Graph\WorkflowGraph;
use App\Engine\NodePackages;
use App\Engine\NodeRegistry;
use App\Engine\Templates\ExpressionTemplateEngine;
use App\Engine\Templates\SafeExpressionLanguage;
use App\Enums\WorkspaceRole;
use App\Models\Credential;
use App\Models\User;
use App\Models\Workspace;
use App\Services\WorkflowApi;
use App\Services\Workflows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The workflow-builder skill the MCP server serves, and the example
 * workflows it ships: each must still import and be publishable once its
 * people and authentication settings are chosen, so a change to a node
 * can't leave an example behind.
 */
class WorkflowBuilderSkillTest extends TestCase
{
    use RefreshDatabase;

    private const SKILL = 'skills/wag-run-workflow-builder';

    /**
     * @return array<string, array{string}>
     */
    public static function examples(): array
    {
        $examples = [];

        foreach (glob(dirname(__DIR__, 3).'/resources/'.self::SKILL.'/assets/examples/*.json') ?: [] as $path) {
            $examples[basename($path)] = [$path];
        }

        return $examples;
    }

    public function test_the_server_serves_the_skill_and_its_files(): void
    {
        Passport::actingAs(User::factory()->create(), [WorkflowApi::SCOPE_MCP]);

        $files = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'skills/list'])
            ->assertOk()
            ->assertJsonPath('result.skills.0.uri', 'skill://wag-run-workflow-builder/SKILL.md')
            ->assertJsonPath('result.skills.0.frontmatter.name', 'wag-run-workflow-builder')
            ->json('result.skills.0.resources.*.uri');

        foreach (['references/building-workflows.md', 'references/node-catalog.md', 'references/expressions.md', 'references/examples.md', 'assets/examples/invoice-approval.json'] as $file) {
            $this->assertContains('skill://wag-run-workflow-builder/'.$file, $files);
        }

        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'resources/read', 'params' => ['uri' => 'skill://wag-run-workflow-builder/SKILL.md']])
            ->assertOk()
            ->assertSee('create-workflow');
    }

    public function test_every_example_the_skill_names_is_shipped(): void
    {
        preg_match_all('/\(`([a-z0-9-]+\.json)`\)/', (string) file_get_contents(resource_path(self::SKILL.'/references/examples.md')), $named);

        $this->assertNotEmpty($named[1]);
        $this->assertEqualsCanonicalizing(array_keys(self::examples()), array_values(array_unique($named[1])));
    }

    #[DataProvider('examples')]
    public function test_an_example_imports_and_can_be_published_once_its_people_and_settings_are_chosen(string $path): void
    {
        $workspace = Workspace::factory()->create();
        $workspace->organization->forceFill(['enabled_node_packages' => array_keys(app(NodePackages::class)->approved())])->save();
        $people = User::factory()->count(2)->memberOf($workspace, WorkspaceRole::Editor)->create();
        $credentials = [
            'api_token' => Credential::factory()->for($workspace)->create(),
            'http_basic' => Credential::factory()->httpBasic()->for($workspace)->create(),
            'smtp' => Credential::factory()->smtp()->for($workspace)->create(),
            's3' => Credential::factory()->s3()->for($workspace)->create(),
            'ai_provider' => Credential::factory()->aiProvider()->for($workspace)->create(),
            'chat_webhook' => Credential::factory()->chatWebhook()->for($workspace)->create(),
            'google' => Credential::factory()->oauth('google')->for($workspace)->create(),
            'github' => Credential::factory()->oauth('github')->for($workspace)->create(),
            'wag_run' => Credential::factory()->for($workspace)->create(['type' => 'wag_run', 'config' => ['url' => '', 'token' => 'token-test']]),
        ];

        $export = WorkflowExport::parse((string) file_get_contents($path));
        $graph = $export['graph']->toArray();
        $registry = app(NodeRegistry::class);

        foreach ($graph['nodes'] as &$node) {
            $this->assertTrue($registry->has($node['type']), "Unknown node type [{$node['type']}].");
            $this->assertExpressionsParse($node['config']);

            foreach ($registry->make($node['type'])->inputs() as $field) {
                if (in_array($field->type, [Field::CREDENTIAL, Field::USER, Field::USERS], true)) {
                    $this->assertEmpty($node['config'][$field->name] ?? null, "Node [{$node['id']}] names a person or an authentication setting of one workspace.");
                }

                if ($field->type === Field::USERS) {
                    $node['config'][$field->name] = $people->pluck('id')->all();
                } elseif ($field->type === Field::USER) {
                    $node['config'][$field->name] = $people->first()->id;
                } elseif ($field->type === Field::CREDENTIAL && $field->required) {
                    $type = collect($field->credentialTypes)->first(fn (string $type) => isset($credentials[$type]));
                    $this->assertNotNull($type, "No authentication setting to give node [{$node['id']}].");
                    $node['config'][$field->name] = $credentials[$type]->id;
                }
            }
        }
        unset($node);

        $workflows = app(Workflows::class);
        $workflow = $workflows->import($workspace, [...$export, 'graph' => WorkflowGraph::fromArray($graph)], $people->first());

        $this->assertSame([], $workflows->problems($workflow, $workflow->draft()));
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function assertExpressionsParse(array $config): void
    {
        $template = app(ExpressionTemplateEngine::class);
        $language = app(SafeExpressionLanguage::class);

        array_walk_recursive($config, function (mixed $value) use ($template, $language): void {
            if (is_string($value) && str_contains($value, '{{')) {
                foreach ($template->expressions($value) as $expression) {
                    $language->parse($expression, ['trigger', 'nodes', 'vars', 'store', 'secrets', 'execution', 'item', 'index', 'loop', 'error']);
                }
            }
        });
    }
}
