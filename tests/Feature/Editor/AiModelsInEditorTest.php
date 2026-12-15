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
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\FakesMcpServers;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class AiModelsInEditorTest extends TestCase
{
    use FakesMcpServers, RefreshDatabase, RunsWorkflows;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->resolveHosts(['ollama.corp.internal' => ['10.20.0.7']]);
        $this->workspace = Workspace::factory()->create();
    }

    /**
     * @param  array<string, mixed>  $config  the AI provider key's settings
     */
    private function editor(array $config, string $model = ''): Testable
    {
        Credential::factory()->for($this->workspace)->aiProvider()->create([
            'id' => $this->settingId('ai'),
            'config' => ['api_key' => 'sk-test', 'base_url' => null, ...$config],
        ]);

        return $this->editorWith(['credential' => $this->settingId('ai'), 'model' => $model]);
    }

    /**
     * @param  array<string, mixed>  $config  the LLM call's settings
     */
    private function editorWith(array $config): Testable
    {
        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(
            ['start' => 'core.manual_trigger', 'ask' => ['core.llm', ['prompt' => 'Hello', ...$config]]],
            ['start->ask'],
        )]);
        $user = User::factory()->memberOf($this->workspace, WorkspaceRole::Editor)->create();

        return Livewire::actingAs($user)->test('pages::workflows.edit', ['workspace' => $this->workspace, 'workflow' => $workflow])
            ->call('selectNode', 'ask');
    }

    public function test_lists_an_openai_style_providers_chat_models_with_the_key(): void
    {
        Http::fake(['api.openai.com/v1/models' => Http::response(['data' => [
            ['id' => 'gpt-6'], ['id' => 'gpt-6-mini'], ['id' => 'text-embedding-3-large'], ['id' => 'whisper-1'], ['id' => 'gpt-image-1'],
        ]])]);

        $this->editor(['provider' => 'openai'])
            ->call('loadAiModels')
            ->assertSet('aiModels.models', ['gpt-6' => null, 'gpt-6-mini' => null])
            ->assertSee(['Reload models', 'Choose a model', 'Search models']);

        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer sk-test'));
    }

    public function test_lists_anthropic_models_with_their_names(): void
    {
        Http::fake(['api.anthropic.com/v1/models*' => Http::response(['data' => [
            ['id' => 'claude-sonnet-5-5', 'display_name' => 'Claude Sonnet 5.5'],
        ]])]);

        $this->editor(['provider' => 'anthropic'])
            ->call('loadAiModels')
            ->assertSet('aiModels.models', ['claude-sonnet-5-5' => 'Claude Sonnet 5.5'])
            ->assertSee('Claude Sonnet 5.5');

        Http::assertSent(fn (Request $request) => $request->hasHeader('x-api-key', 'sk-test') && $request->hasHeader('anthropic-version'));
    }

    public function test_lists_only_gemini_models_that_can_generate_content(): void
    {
        Http::fake(['generativelanguage.googleapis.com/v1beta/models*' => Http::response(['models' => [
            ['name' => 'models/gemini-3-pro', 'displayName' => 'Gemini 3 Pro', 'supportedGenerationMethods' => ['generateContent', 'countTokens']],
            ['name' => 'models/text-embedding-005', 'supportedGenerationMethods' => ['embedContent']],
        ]])]);

        $this->editor(['provider' => 'gemini'])
            ->call('loadAiModels')
            ->assertSet('aiModels.models', ['gemini-3-pro' => 'Gemini 3 Pro']);

        Http::assertSent(fn (Request $request) => $request->hasHeader('x-goog-api-key', 'sk-test'));
    }

    public function test_lists_cohere_chat_models_from_its_v1_api(): void
    {
        Http::fake(['api.cohere.com/v1/models*' => Http::response(['models' => [['name' => 'command-a']]])]);

        $this->editor(['provider' => 'cohere'])
            ->call('loadAiModels')
            ->assertSet('aiModels.models', ['command-a' => null]);

        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'endpoint=chat'));
    }

    public function test_lists_the_models_pulled_onto_an_allowlisted_ollama_server(): void
    {
        $this->workspace->update(['internal_allowlist' => ['ollama.corp.internal']]);
        Http::fake(['ollama.corp.internal:11434/api/tags' => Http::response(['models' => [['name' => 'llama4:8b'], ['name' => 'qwen3:14b']]])]);

        $this->editor(['provider' => 'ollama', 'base_url' => 'http://ollama.corp.internal:11434', 'api_key' => ''])
            ->call('loadAiModels')
            ->assertSet('aiModels.models', ['llama4:8b' => null, 'qwen3:14b' => null]);
    }

    public function test_an_internal_base_url_needs_the_workspace_allowlist(): void
    {
        Http::fake();

        $this->editor(['provider' => 'ollama', 'base_url' => 'http://ollama.corp.internal:11434', 'api_key' => ''])
            ->call('loadAiModels')
            ->assertSee('internal address 10.20.0.7');

        Http::assertNothingSent();
    }

    public function test_says_why_the_provider_refused(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'Incorrect API key provided.']], 401)]);

        $this->editor(['provider' => 'openai'])
            ->call('loadAiModels')
            ->assertSet('aiModels.models', null)
            ->assertSee('The provider refused (401): Incorrect API key provided.');
    }

    public function test_asks_for_a_key_before_listing(): void
    {
        Http::fake();

        $this->editorWith(['credential' => '', 'model' => ''])
            ->call('loadAiModels')
            ->assertSee('Choose an AI provider key to list its models.');

        Http::assertNothingSent();
    }

    public function test_picking_a_listed_model_saves_it(): void
    {
        Http::fake(['api.openai.com/v1/models' => Http::response(['data' => [['id' => 'gpt-6']]])]);

        $editor = $this->editor(['provider' => 'openai'])
            ->call('loadAiModels')
            ->call('pickAiModel', 'gpt-6')
            ->assertSet('form.model', 'gpt-6');

        $this->assertSame('gpt-6', $editor->get('workflow')->fresh()->draft()->node('ask')->config['model']);
    }

    public function test_a_model_the_provider_did_not_list_cannot_be_picked_but_can_be_typed(): void
    {
        Http::fake(['api.openai.com/v1/models' => Http::response(['data' => [['id' => 'gpt-6']]])]);

        $this->editor(['provider' => 'openai'], model: 'my-azure-deployment')
            ->call('loadAiModels')
            ->assertSee("The provider doesn't list this model")
            ->call('pickAiModel', 'made-up-model')
            ->assertSet('form.model', 'my-azure-deployment');
    }
}
