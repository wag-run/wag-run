<?php

namespace App\Engine\Nodes\Actions;

use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Enums\NodeKind;
use App\Services\McpToolResponses;

/**
 * Answers the tool call or resource read that started the run, through its
 * MCP server trigger. The run carries on after it, so a workflow can answer
 * an assistant quickly and then do the slow work, such as waiting for an
 * approval.
 *
 * Only the first answer is sent, and only while the caller still waits.
 * Not sending is never a failure: the output says whether it was sent and,
 * if not, why (see McpToolResponses for the reasons).
 *
 * Placeholders are filled in with real values, secrets included, as an HTTP
 * call's body is; the step's recorded input is masked as usual.
 */
class RespondToMcpCall extends Node
{
    public const MAX_BYTES = HttpRequest::MAX_BODY_BYTES;

    public function __construct(protected McpToolResponses $responses) {}

    public static function type(): string
    {
        return 'core.respond_to_mcp_call';
    }

    public function label(): string
    {
        return __('nodes.respond_to_mcp_call.label');
    }

    public function description(): string
    {
        return __('nodes.respond_to_mcp_call.description');
    }

    public function kind(): NodeKind
    {
        return NodeKind::Action;
    }

    public function category(): string
    {
        return __('common.flow');
    }

    public function icon(): string
    {
        return 'arrow-uturn-left';
    }

    public function hasErrorPort(): bool
    {
        return false;
    }

    public function inputs(): array
    {
        return [
            new Field('content_type', __('nodes.respond_to_mcp_call.answer_with'), Field::SELECT, default: 'json', options: [
                'json' => __('nodes.respond_to_webhook.json'),
                'text' => __('nodes.respond_to_webhook.text'),
            ]),
            new Field('content', __('nodes.respond_to_mcp_call.content'), Field::TEXTAREA, required: true, templated: true, description: __('nodes.respond_to_mcp_call.content_help'), jsonWhen: ['content_type' => 'json']),
            new Field('is_error', __('nodes.respond_to_mcp_call.report_as_an_error'), Field::BOOLEAN, default: false, description: __('nodes.respond_to_mcp_call.report_as_an_error_help')),
        ];
    }

    public function outputs(array $config = []): array
    {
        return [
            new Output('sent', __('nodes.respond_to_webhook.sent'), 'boolean', __('nodes.respond_to_webhook.sent_help')),
            new Output('reason', __('nodes.respond_to_webhook.reason'), 'string', __('nodes.respond_to_mcp_call.reason_help')),
        ];
    }

    public function execute(NodeContext $context): NodeResult
    {
        $content = $context->input('content');

        if ($context->input('content_type', 'json') === 'json' && is_string($content)) {
            $content = json_decode($content, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                return NodeResult::fail(__('nodes.respond_to_webhook.json_body_is_not_valid', ['error' => json_last_error_msg()]), retryable: false);
            }
        }

        $answer = McpToolResponses::answer($content, (bool) $context->input('is_error', false));

        if (strlen($answer['body']) > self::MAX_BYTES) {
            return NodeResult::fail(__('nodes.respond_to_webhook.body_too_large', ['limit' => '1 MB']), retryable: false);
        }

        if (! $this->responses->hasCaller($context->execution)) {
            return NodeResult::complete(['sent' => false, 'reason' => McpToolResponses::NO_CALLER]);
        }

        $reason = $this->responses->respond($context->execution, $answer);

        return NodeResult::complete($reason === null ? ['sent' => true] : ['sent' => false, 'reason' => $reason]);
    }
}
