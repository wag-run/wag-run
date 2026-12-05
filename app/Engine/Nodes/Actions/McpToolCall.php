<?php

namespace App\Engine\Nodes\Actions;

use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Enums\NodeKind;
use App\Models\DelegatedAccess;
use App\Services\McpServers;
use Laravel\Mcp\Client;
use Laravel\Mcp\Client\Schema\ToolResult;
use RuntimeException;
use Throwable;

/**
 * Calls one tool on a remote MCP server over streamable HTTP, the mirror
 * image of the MCP server wag.run offers. One node reaches any service with
 * an MCP server, without an integration built for each.
 *
 * The tool's text comes back as text, its structured content as data, and
 * any images or audio it returns as workflow files.
 */
class McpToolCall extends Node
{
    /**
     * The most text kept from a tool's answer.
     */
    public const MAX_TEXT_BYTES = 1_048_576;

    public function __construct(protected McpServers $servers) {}

    public static function type(): string
    {
        return 'core.mcp_tool';
    }

    public function label(): string
    {
        return __('nodes.mcp_tool.label');
    }

    public function description(): string
    {
        return __('nodes.mcp_tool.description');
    }

    public function kind(): NodeKind
    {
        return NodeKind::Action;
    }

    public function category(): string
    {
        return __('nodes.llm_call.ai');
    }

    public function icon(): string
    {
        return 'wrench-screwdriver';
    }

    public function timeout(): int
    {
        return 360;
    }

    public function inputs(): array
    {
        return [
            new Field('server_url', __('nodes.mcp_tool.server_url'), Field::TEXT, required: true, templated: true, description: __('nodes.mcp_tool.server_url_help')),
            new Field('credential', __('common.authentication'), Field::CREDENTIAL, credentialTypes: ['mcp_oauth', 'api_token', 'http_basic', 'oauth2', DelegatedAccess::CREDENTIAL_TYPE]),
            new Field('tool', __('nodes.mcp_tool.tool'), Field::MCP_TOOL, required: true),
            new Field('arguments', __('nodes.mcp_tool.arguments'), Field::JSON, templated: true, description: __('nodes.mcp_tool.arguments_help')),
            new Field('fail_on_tool_error', __('nodes.mcp_tool.fail_on_tool_error'), Field::BOOLEAN, default: true, description: __('nodes.mcp_tool.fail_on_tool_error_help')),
            new Field('timeout', __('common.timeout_seconds'), Field::NUMBER, default: 60),
        ];
    }

    public function outputs(array $config = []): array
    {
        return [
            new Output('text', __('nodes.mcp_tool.text'), 'string', __('nodes.mcp_tool.text_help')),
            new Output('data', __('nodes.mcp_tool.data'), 'any', __('nodes.mcp_tool.data_help')),
            new Output('is_error', __('nodes.mcp_tool.is_error'), 'boolean', __('nodes.mcp_tool.is_error_help')),
            new Output('files', __('nodes.mcp_tool.files'), 'array', __('nodes.mcp_tool.files_help')),
            new Output('content', __('nodes.mcp_tool.content'), 'array', __('nodes.mcp_tool.content_help')),
        ];
    }

    public function execute(NodeContext $context): NodeResult
    {
        $url = trim((string) $context->input('server_url'));
        $tool = trim((string) $context->input('tool'));
        $arguments = $this->arguments($context->input('arguments'));

        if ($arguments === null) {
            return NodeResult::fail(__('nodes.mcp_tool.arguments_must_be_an_object'), retryable: false);
        }

        $client = null;

        try {
            $client = $this->servers->client(
                $context->workspace(),
                $url,
                $context->credential($context->input('credential')),
                max(1, min(300, (int) $context->input('timeout', 60))),
                $context->execution,
            );

            $result = $this->call($client, $tool, $arguments);
        } catch (Throwable $e) {
            return NodeResult::fail($this->servers->describe($e, $url), retryable: $this->servers->isRetryable($e));
        } finally {
            $this->servers->disconnect($client);
        }

        try {
            $output = $this->output($context, $result);
        } catch (RuntimeException $e) {
            return NodeResult::fail($e->getMessage(), retryable: false);
        }

        if ($result->isError && $context->input('fail_on_tool_error', true)) {
            return NodeResult::fail(
                __('nodes.mcp_tool.tool_reported_an_error', ['tool' => $tool, 'message' => $output['text'] !== '' ? $output['text'] : __('nodes.mcp_tool.no_message')]),
                retryable: false,
                output: $output,
            );
        }

        return NodeResult::complete($output);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    protected function call(Client $client, string $tool, array $arguments): ToolResult
    {
        return $client->connect()->callTool($tool, $arguments);
    }

    /**
     * The tool's arguments as an object: JSON text, or a placeholder for
     * one. Null when they are something else, such as a list.
     *
     * @return array<string, mixed>|null
     */
    protected function arguments(mixed $value): ?array
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return [];
        }

        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        if (! is_array($value)) {
            return null;
        }

        return $value === [] || ! array_is_list($value) ? $value : null;
    }

    /**
     * The node's output: the text parts joined, the structured content, and
     * images and audio stored as workflow files. The content keeps every
     * part as the server sent it, except the base64 of images and audio,
     * which is replaced by the file it was stored as.
     *
     * @return array{text: string, data: array<string, mixed>|null, is_error: bool, files: list<array<string, mixed>>, content: list<array<string, mixed>>}
     */
    protected function output(NodeContext $context, ToolResult $result): array
    {
        $files = [];
        $content = [];

        foreach ($result->content as $index => $part) {
            $type = $part['type'] ?? null;

            if (in_array($type, ['image', 'audio'], true) && is_string($part['data'] ?? null)) {
                $bytes = base64_decode($part['data'], true);

                if ($bytes === false) {
                    throw new RuntimeException(__('nodes.mcp_tool.not_valid_base64', ['type' => $type]));
                }

                $mime = is_string($part['mimeType'] ?? null) ? $part['mimeType'] : null;
                $file = $context->storeFile($bytes, $this->fileName($type, $index, $mime), $mime);
                $files[] = $file;
                $part = [...array_diff_key($part, ['data' => true]), 'file' => $file];
            }

            $content[] = $part;
        }

        $text = $result->text();

        if (strlen($text) > self::MAX_TEXT_BYTES) {
            $text = mb_strcut($text, 0, self::MAX_TEXT_BYTES);
        }

        return [
            'text' => $text,
            'data' => $result->structuredContent,
            'is_error' => $result->isError,
            'files' => $files,
            'content' => $content,
        ];
    }

    protected function fileName(string $type, int $index, ?string $mime): string
    {
        $extension = $mime && str_contains($mime, '/') ? preg_replace('/[^a-z0-9]+/', '', strtolower(explode('/', $mime)[1])) : '';

        return $type.'-'.($index + 1).($extension ? ".{$extension}" : '');
    }
}
