<?php

namespace Tests\Feature\Editor;

use App\Enums\WorkspaceRole;
use App\Models\Credential;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\EditsWorkflows;
use Tests\Concerns\FakesMcpServers;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class AiModelsInEditorTest extends TestCase
{
    use EditsWorkflows, FakesMcpServers, RefreshDatabase, RunsWorkflows;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->resolveHosts(['ollama.corp.internal' => ['10.20.0.7']]);
        $this->workspace = Workspace::factory()->create();
    }

    /**
     * Open the editor on an LLM call using an AI provider key with these
     * settings, and list its models, as the "Load models" button does.
     *
     * @param  array<string, mixed>  $config  the AI provider key's settings
     */
    private function loadModels(array $config, string $model = ''): Workflow
    {
        Credential::factory()->for($this->workspace)->aiProvider()->create([
            'id' => $this->settingId('ai'),
            'config' => ['api_key' => 'sk-test', 'base_url' => null, ...$config],
        ]);

        return $this->loadModelsWith(['credential' => $this->settingId('ai'), 'model' => $model]);
    }

    /**
     * @param  array<string, mixed>  $config  the LLM call's settings
     */
    private function loadModelsWith(array $config): Workflow
    {
        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(
            ['start' => 'core.manual_trigger', 'ask' => ['core.llm', ['prompt' => 'Hello', ...$config]]],
            ['start->ask'],
        )]);
        $user = User::factory()->memberOf($this->workspace, WorkspaceRole::Editor)->create();

        $this->openEditor($user, $workflow, 'ask')->assertOk();

        $this->post($this->editorRoute('nodes.ai-models', $workflow, ['node' => 'ask']))
            ->assertRedirect($this->editorUrl($workflow, 'ask'))
            ->assertInertiaFlash('aiModels.node', 'ask');

        return $workflow;
    }

    /**
     * The models listed, as the page receives them.
     *
     * @return array<string, string|null>|null
     */
    private function listedModels(): ?array
    {
        $models = $this->flashed('aiModels.models');

        return $models === null ? null : (array) $models;
    }

    public function test_lists_an_openai_style_providers_chat_models_with_the_key(): void
    {
        Http::fake(['api.openai.com/v1/models' => Http::response(['data' => [
            ['id' => 'gpt-6'], ['id' => 'gpt-6-mini'], ['id' => 'text-embedding-3-large'], ['id' => 'whisper-1'], ['id' => 'gpt-image-1'],
        ]])]);

        $this->loadModels(['provider' => 'openai']);

        $this->assertSame(['gpt-6' => null, 'gpt-6-mini' => null], $this->listedModels());
        $this->assertNull($this->flashed('aiModels.error'));
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer sk-test'));
    }

    public function test_lists_anthropic_models_with_their_names(): void
    {
        Http::fake(['api.anthropic.com/v1/models*' => Http::response(['data' => [
            ['id' => 'claude-sonnet-5-5', 'display_name' => 'Claude Sonnet 5.5'],
        ]])]);

        $this->loadModels(['provider' => 'anthropic']);

        $this->assertSame(['claude-sonnet-5-5' => 'Claude Sonnet 5.5'], $this->listedModels());
        Http::assertSent(fn (Request $request) => $request->hasHeader('x-api-key', 'sk-test') && $request->hasHeader('anthropic-version'));
    }

    public function test_lists_only_gemini_models_that_can_generate_content(): void
    {
        Http::fake(['generativelanguage.googleapis.com/v1beta/models*' => Http::response(['models' => [
            ['name' => 'models/gemini-3-pro', 'displayName' => 'Gemini 3 Pro', 'supportedGenerationMethods' => ['generateContent', 'countTokens']],
            ['name' => 'models/text-embedding-005', 'supportedGenerationMethods' => ['embedContent']],
        ]])]);

        $this->loadModels(['provider' => 'gemini']);

        $this->assertSame(['gemini-3-pro' => 'Gemini 3 Pro'], $this->listedModels());
        Http::assertSent(fn (Request $request) => $request->hasHeader('x-goog-api-key', 'sk-test'));
    }

    public function test_lists_cohere_chat_models_from_its_v1_api(): void
    {
        Http::fake(['api.cohere.com/v1/models*' => Http::response(['models' => [['name' => 'command-a']]])]);

        $this->loadModels(['provider' => 'cohere']);

        $this->assertSame(['command-a' => null], $this->listedModels());
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'endpoint=chat'));
    }

    public function test_lists_the_models_pulled_onto_an_allowlisted_ollama_server(): void
    {
        $this->workspace->update(['internal_allowlist' => ['ollama.corp.internal']]);
        Http::fake(['ollama.corp.internal:11434/api/tags' => Http::response(['models' => [['name' => 'llama4:8b'], ['name' => 'qwen3:14b']]])]);

        $this->loadModels(['provider' => 'ollama', 'base_url' => 'http://ollama.corp.internal:11434', 'api_key' => '']);

        $this->assertSame(['llama4:8b' => null, 'qwen3:14b' => null], $this->listedModels());
    }

    public function test_an_internal_base_url_needs_the_workspace_allowlist(): void
    {
        Http::fake();

        $this->loadModels(['provider' => 'ollama', 'base_url' => 'http://ollama.corp.internal:11434', 'api_key' => '']);

        $this->assertStringContainsString('internal address 10.20.0.7', $this->flashed('aiModels.error'));
        Http::assertNothingSent();
    }

    public function test_says_why_the_provider_refused(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'Incorrect API key provided.']], 401)]);

        $this->loadModels(['provider' => 'openai']);

        $this->assertNull($this->listedModels());
        $this->assertSame('The provider refused (401): Incorrect API key provided.', $this->flashed('aiModels.error'));
    }

    public function test_asks_for_a_key_before_listing(): void
    {
        Http::fake();

        $this->loadModelsWith(['credential' => '', 'model' => '']);

        $this->assertSame('Choose an AI provider key to list its models.', $this->flashed('aiModels.error'));
        Http::assertNothingSent();
    }

    public function test_picking_a_listed_model_saves_it(): void
    {
        Http::fake(['api.openai.com/v1/models' => Http::response(['data' => [['id' => 'gpt-6']]])]);

        $workflow = $this->loadModels(['provider' => 'openai']);
        $this->updateNode($workflow, 'ask', ['form' => ['model' => 'gpt-6']])->assertSessionHasNoErrors();

        $this->assertSame('gpt-6', $workflow->fresh()->draft()->node('ask')->config['model']);
        $this->assertSame('gpt-6', $this->editorProps($workflow, 'inspector.form.model'));
    }
}
