<?php

namespace App\Services;

use App\Credentials\Types\AiProvider;
use App\Engine\Nodes\Actions\LlmCall;
use App\Models\Credential;
use App\Models\Workspace;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Lists the models an AI provider key can use, for the LLM call's model
 * picker. Each provider is asked at the same address the LLM call sends
 * prompts to, through the network guard, so a base URL on an internal
 * address needs the workspace's allowlist here too.
 */
class AiModels
{
    /**
     * The most models listed for the editor.
     */
    public const MAX_MODELS = 1000;

    /**
     * Each provider's API address when the key has no base URL, as the AI
     * SDK uses it.
     *
     * @var array<string, string>
     */
    public const BASE_URLS = [
        'anthropic' => 'https://api.anthropic.com/v1',
        'openai' => 'https://api.openai.com/v1',
        'gemini' => 'https://generativelanguage.googleapis.com/v1beta',
        'mistral' => 'https://api.mistral.ai/v1',
        'groq' => 'https://api.groq.com/openai/v1',
        'xai' => 'https://api.x.ai/v1',
        'deepseek' => 'https://api.deepseek.com/v1',
        'openrouter' => 'https://openrouter.ai/api/v1',
        'cohere' => 'https://api.cohere.com/v2',
        'ollama' => LlmCall::OLLAMA_URL,
    ];

    /**
     * Models in OpenAI-style lists that can't answer a prompt, such as
     * embedding, speech, and image models.
     */
    public const NOT_FOR_CHAT = '/embed|whisper|tts|dall-e|moderation|transcribe|babbage|davinci|-image|^text-|rerank/i';

    /**
     * The models the key can use, by ID, each with a name to show when the
     * provider gives one that differs from the ID.
     *
     * @return array<string, ?string>
     *
     * @throws RuntimeException with a message for people when the provider can't be reached or refuses
     */
    public function models(Workspace $workspace, Credential $credential): array
    {
        $provider = (string) ($credential->config['provider'] ?? '');

        if ($credential->type !== 'ai_provider' || ! array_key_exists($provider, AiProvider::PROVIDERS)) {
            throw new RuntimeException(__('nodes.llm_call.choose_an_ai_provider_key'));
        }

        $base = rtrim(trim((string) ($credential->config['base_url'] ?? '')) ?: (self::BASE_URLS[$provider] ?? ''), '/');

        if ($base === '') {
            throw new RuntimeException(__('workflows.editor.ai_models.needs_a_base_url'));
        }

        $key = trim((string) ($credential->config['api_key'] ?? ''));

        try {
            $models = match ($provider) {
                'anthropic' => $this->anthropic($workspace, $base, $key),
                'gemini' => $this->gemini($workspace, $base, $key),
                'cohere' => $this->cohere($workspace, $base, $key),
                'ollama' => $this->ollama($workspace, $base),
                default => $this->openAiStyle($workspace, $base, $key),
            };
        } catch (ConnectionException $e) {
            throw new RuntimeException(__('workflows.editor.ai_models.could_not_reach', ['provider' => AiProvider::PROVIDERS[$provider], 'message' => $e->getMessage()]), previous: $e);
        }

        ksort($models, SORT_NATURAL | SORT_FLAG_CASE);

        return array_slice($models, 0, self::MAX_MODELS, true);
    }

    /**
     * @return array<string, ?string>
     */
    protected function openAiStyle(Workspace $workspace, string $base, string $key): array
    {
        $response = $this->send($this->request($workspace)->when($key !== '', fn (PendingRequest $request) => $request->withToken($key)), "{$base}/models");
        $models = [];

        foreach ((array) $response->json('data', []) as $model) {
            $id = is_array($model) ? (string) ($model['id'] ?? '') : '';

            if ($id !== '' && ! preg_match(self::NOT_FOR_CHAT, $id)) {
                $models[$id] = $this->label($id, $model['name'] ?? null);
            }
        }

        return $models;
    }

    /**
     * @return array<string, ?string>
     */
    protected function anthropic(Workspace $workspace, string $base, string $key): array
    {
        $response = $this->send($this->request($workspace)->withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01']), "{$base}/models", ['limit' => 1000]);
        $models = [];

        foreach ((array) $response->json('data', []) as $model) {
            $id = is_array($model) ? (string) ($model['id'] ?? '') : '';

            if ($id !== '') {
                $models[$id] = $this->label($id, $model['display_name'] ?? null);
            }
        }

        return $models;
    }

    /**
     * Gemini lists every model with what it can do; only those that can
     * generate content answer a prompt.
     *
     * @return array<string, ?string>
     */
    protected function gemini(Workspace $workspace, string $base, string $key): array
    {
        $response = $this->send($this->request($workspace)->withHeaders(['x-goog-api-key' => $key]), "{$base}/models", ['pageSize' => 1000]);
        $models = [];

        foreach ((array) $response->json('models', []) as $model) {
            $id = is_array($model) ? preg_replace('#^models/#', '', (string) ($model['name'] ?? '')) : '';

            if ($id !== '' && in_array('generateContent', (array) ($model['supportedGenerationMethods'] ?? []), true)) {
                $models[$id] = $this->label($id, $model['displayName'] ?? null);
            }
        }

        return $models;
    }

    /**
     * Cohere chats through its v2 API but lists models in v1, filtered to
     * those that can chat.
     *
     * @return array<string, ?string>
     */
    protected function cohere(Workspace $workspace, string $base, string $key): array
    {
        $response = $this->send($this->request($workspace)->withToken($key), preg_replace('#/v2$#', '/v1', $base).'/models', ['endpoint' => 'chat', 'page_size' => 1000]);
        $models = [];

        foreach ((array) $response->json('models', []) as $model) {
            $id = is_array($model) ? (string) ($model['name'] ?? '') : '';

            if ($id !== '') {
                $models[$id] = null;
            }
        }

        return $models;
    }

    /**
     * Ollama lists the models pulled onto the server.
     *
     * @return array<string, ?string>
     */
    protected function ollama(Workspace $workspace, string $base): array
    {
        $response = $this->send($this->request($workspace), preg_replace('#/v1$#', '', $base).'/api/tags');
        $models = [];

        foreach ((array) $response->json('models', []) as $model) {
            $id = is_array($model) ? (string) ($model['name'] ?? $model['model'] ?? '') : '';

            if ($id !== '') {
                $models[$id] = null;
            }
        }

        return $models;
    }

    protected function request(Workspace $workspace): PendingRequest
    {
        return Http::guarded($workspace)->acceptJson()->timeout(20);
    }

    /**
     * @param  array<string, mixed>  $query
     *
     * @throws RuntimeException when the provider refuses
     */
    protected function send(PendingRequest $request, string $url, array $query = []): Response
    {
        $response = $request->get($url, $query);

        if ($response->failed()) {
            $message = $response->json('error.message') ?? $response->json('message') ?? $response->json('error');

            throw new RuntimeException(__('workflows.editor.ai_models.provider_refused', [
                'status' => $response->status(),
                'message' => is_string($message) && $message !== '' ? $message : $response->reason(),
            ]));
        }

        return $response;
    }

    protected function label(string $id, mixed $name): ?string
    {
        return is_string($name) && $name !== '' && $name !== $id ? $name : null;
    }
}
