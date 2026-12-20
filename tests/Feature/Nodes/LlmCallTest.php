<?php

namespace Tests\Feature\Nodes;

use App\Engine\Nodes\Actions\LlmCall;
use App\Enums\ExecutionStatus;
use App\Models\Credential;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Support\HostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\AnonymousAgent;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\StructuredAnonymousAgent;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class LlmCallTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    /**
     * @param  array<string, mixed>  $config
     */
    private function llmWorkflow(array $config, ?Workspace $workspace = null): Workflow
    {
        $workspace ??= Workspace::factory()->create();
        Credential::factory()->for($workspace)->aiProvider('anthropic')->create(['id' => $this->settingId('claude'), 'description' => 'claude']);

        return $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'ask' => ['core.llm', ['credential' => $this->settingId('claude'), 'model' => 'claude-sonnet-5-5', ...$config]]],
            ['start->ask'],
        ), $workspace);
    }

    public function test_returns_free_text_for_a_templated_prompt(): void
    {
        AnonymousAgent::fake(['A short summary.']);
        $workflow = $this->llmWorkflow(['system' => 'Be brief.', 'prompt' => 'Summarize order {{ trigger.values.id }}']);

        $execution = $this->runWorkflow($workflow, ['values' => ['id' => 42]]);

        $this->assertSame(ExecutionStatus::Complete, $execution->status);
        $this->assertSame('A short summary.', $this->stepFor($execution, 'ask')->output['text']);
        AnonymousAgent::assertPrompted(fn (AgentPrompt $prompt) => $prompt->prompt === 'Summarize order 42'
            && $prompt->agent->instructions() === 'Be brief.'
            && $prompt->provider->driver() === 'anthropic'
            && $prompt->provider->providerCredentials() === ['key' => Credential::sole()->config['api_key']]);
    }

    public function test_returns_structured_data_matching_the_schema(): void
    {
        StructuredAnonymousAgent::fake([['sentiment' => 'positive', 'score' => 9]]);
        $workflow = $this->llmWorkflow([
            'prompt' => 'Rate this review',
            'output' => 'structured',
            'schema' => [['name' => 'sentiment', 'type' => 'string'], ['name' => 'score', 'type' => 'integer']],
        ]);

        $execution = $this->runWorkflow($workflow);

        $this->assertSame(['sentiment' => 'positive', 'score' => 9], $this->stepFor($execution, 'ask')->output['data']);
        StructuredAnonymousAgent::assertPrompted(fn (AgentPrompt $prompt) => array_map(fn (Type $type) => $type->toArray(), $prompt->agent->schema(new JsonSchemaTypeFactory))
            === ['sentiment' => ['type' => 'string'], 'score' => ['type' => 'integer']]);
    }

    public function test_structured_fields_become_outputs_for_the_data_picker(): void
    {
        $outputs = app(LlmCall::class)->outputs([
            'output' => 'structured',
            'schema' => [['name' => 'sentiment', 'type' => 'string'], ['name' => 'tags', 'type' => 'array']],
        ]);

        $this->assertSame(['sentiment', 'tags'], array_map(fn ($child) => $child->name, $outputs[0]->children));
        $this->assertSame('array', $outputs[0]->children[1]->type);
    }

    public function test_asks_the_model_the_node_names_and_not_the_providers_default(): void
    {
        AnonymousAgent::fake(['ok']);
        $workflow = $this->llmWorkflow(['model' => 'claude-haiku-5-5', 'prompt' => 'hi']);

        $this->runWorkflow($workflow);

        AnonymousAgent::assertPrompted(fn (AgentPrompt $prompt) => $prompt->model === 'claude-haiku-5-5');
    }

    public function test_refuses_a_base_url_on_an_internal_address(): void
    {
        AnonymousAgent::fake(['ok']);
        $workflow = $this->llmWorkflow(['prompt' => 'hi']);
        Credential::sole()->update(['config' => ['provider' => 'openai-compatible', 'api_key' => 'sk-test', 'base_url' => 'http://10.0.0.5/v1']]);

        $execution = $this->runWorkflow($workflow);

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertStringContainsString('internal address 10.0.0.5', $execution->error['message']);
        AnonymousAgent::assertNeverPrompted();
    }

    public function test_a_base_url_that_redirects_to_an_internal_address_is_refused_there(): void
    {
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return $host === 'llm.example.com' ? ['93.184.215.14'] : parent::resolve($host);
            }
        });
        Http::preventStrayRequests();
        Http::fake([
            'llm.example.com/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
            '169.254.169.254/*' => Http::response(['choices' => [['message' => ['content' => 'metadata']]]]),
        ]);
        $workflow = $this->llmWorkflow(['prompt' => 'hi']);
        Credential::sole()->update(['config' => ['provider' => 'openai-compatible', 'api_key' => 'sk-test', 'base_url' => 'https://llm.example.com/v1']]);

        $execution = $this->runWorkflow($workflow);

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertStringContainsString('internal address 169.254.169.254', $execution->error['message']);
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://llm.example.com/'));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '169.254.169.254'));
    }

    public function test_calls_a_local_ollama_server_on_the_workspace_allowlist(): void
    {
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return $host === 'localhost' ? ['127.0.0.1'] : parent::resolve($host);
            }
        });
        AnonymousAgent::fake(['ok']);
        $workflow = $this->llmWorkflow(['prompt' => 'hi'], Workspace::factory()->create(['internal_allowlist' => ['localhost']]));
        Credential::sole()->update(['config' => ['provider' => 'ollama']]);

        $execution = $this->runWorkflow($workflow);

        $this->assertSame(ExecutionStatus::Complete, $execution->status);
        AnonymousAgent::assertPrompted(fn (AgentPrompt $prompt) => $prompt->provider->additionalConfiguration()['url'] === LlmCall::OLLAMA_URL);
    }

    public function test_requires_an_ai_provider_key_from_the_workspace(): void
    {
        AnonymousAgent::fake();
        $workspace = Workspace::factory()->create();
        Credential::factory()->for($workspace)->create(['id' => $this->settingId('not_ai'), 'description' => 'not_ai']);
        $workflow = $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'ask' => ['core.llm', ['credential' => $this->settingId('not_ai'), 'model' => 'm', 'prompt' => 'hi']]],
            ['start->ask'],
        ), $workspace);

        $execution = $this->runWorkflow($workflow);

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertSame('Choose an AI provider key from this workspace\'s credentials.', $execution->error['message']);
        AnonymousAgent::assertNeverPrompted();
    }
}
