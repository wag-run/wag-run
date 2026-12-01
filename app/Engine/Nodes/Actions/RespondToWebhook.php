<?php

namespace App\Engine\Nodes\Actions;

use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Enums\NodeKind;
use App\Services\WebhookResponses;

/**
 * Answers the request that started the run, when its Webhook trigger is set
 * to wait for the workflow's response. The run carries on after it, so a
 * workflow can answer quickly and then do the slow work.
 *
 * Only the first answer is sent, and only while the caller still waits.
 * Not sending is never a failure: the output says whether it was sent and,
 * if not, why (see WebhookResponses for the reasons).
 *
 * Placeholders are filled in with real values, secrets included, as an HTTP
 * call's body is; the step's recorded input is masked as usual.
 */
class RespondToWebhook extends Node
{
    public const MAX_BODY_BYTES = HttpRequest::MAX_BODY_BYTES;

    public const CONTENT_TYPES = [
        'json' => 'application/json',
        'text' => 'text/plain; charset=UTF-8',
        'html' => 'text/html; charset=UTF-8',
    ];

    public function __construct(protected WebhookResponses $responses) {}

    public static function type(): string
    {
        return 'core.respond_to_webhook';
    }

    public function label(): string
    {
        return __('nodes.respond_to_webhook.respond_to_webhook');
    }

    public function description(): string
    {
        return __('nodes.respond_to_webhook.description');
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
            new Field('status', __('nodes.respond_to_webhook.status_code'), Field::NUMBER, required: true, default: 200, description: __('nodes.respond_to_webhook.status_code_help')),
            new Field('headers', __('common.headers'), Field::KEY_VALUE, templated: true, description: __('nodes.respond_to_webhook.headers_help')),
            new Field('body_type', __('common.body'), Field::SELECT, default: 'json', options: [
                'none' => __('nodes.respond_to_webhook.none'),
                'json' => __('nodes.respond_to_webhook.json'),
                'text' => __('nodes.respond_to_webhook.text'),
                'html' => __('nodes.respond_to_webhook.html'),
            ]),
            new Field('body', __('nodes.respond_to_webhook.body_content'), Field::TEXTAREA, templated: true, description: __('nodes.respond_to_webhook.body_content_help'), visibleWhen: ['body_type' => ['json', 'text', 'html']], jsonWhen: ['body_type' => 'json']),
        ];
    }

    public function outputs(array $config = []): array
    {
        return [
            new Output('sent', __('nodes.respond_to_webhook.sent'), 'boolean', __('nodes.respond_to_webhook.sent_help')),
            new Output('status', __('nodes.respond_to_webhook.status_code'), 'number'),
            new Output('reason', __('nodes.respond_to_webhook.reason'), 'string', __('nodes.respond_to_webhook.reason_help')),
        ];
    }

    public function configProblems(array $config): array
    {
        $problems = [];

        if ($this->statusCode($config['status'] ?? 200) === null) {
            $problems[] = __('nodes.respond_to_webhook.status_code_must_be_between');
        }

        foreach (array_keys((array) ($config['headers'] ?? [])) as $name) {
            if (in_array(strtolower(trim((string) $name)), WebhookResponses::REFUSED_HEADERS, true)) {
                $problems[] = __('nodes.respond_to_webhook.header_cannot_be_set', ['header' => trim((string) $name)]);
            }
        }

        return $problems;
    }

    public function execute(NodeContext $context): NodeResult
    {
        $status = $this->statusCode($context->input('status', 200));

        if ($status === null) {
            return NodeResult::fail(__('nodes.respond_to_webhook.status_code_must_be_between'), retryable: false);
        }

        $type = (string) $context->input('body_type', 'json');
        $body = $type === 'none' ? '' : $this->body($context->input('body'), $type);

        if ($body instanceof NodeResult) {
            return $body;
        }

        if (! mb_check_encoding($body, 'UTF-8')) {
            return NodeResult::fail(__('nodes.respond_to_webhook.body_is_not_text'), retryable: false);
        }

        if (strlen($body) > self::MAX_BODY_BYTES) {
            return NodeResult::fail(__('nodes.respond_to_webhook.body_too_large', ['limit' => '1 MB']), retryable: false);
        }

        $headers = $this->headers((array) $context->input('headers', []), $type);

        if ($headers instanceof NodeResult) {
            return $headers;
        }

        if (! $this->responses->hasCaller($context->execution)) {
            return NodeResult::complete(['sent' => false, 'status' => $status, 'reason' => WebhookResponses::NO_CALLER]);
        }

        $reason = $this->responses->respond($context->execution, [
            'status' => $status,
            'headers' => $headers,
            'body' => $body,
        ]);

        return NodeResult::complete($reason === null
            ? ['sent' => true, 'status' => $status]
            : ['sent' => false, 'status' => $status, 'reason' => $reason]);
    }

    /**
     * A whole status code from 200 to 599, or null.
     */
    protected function statusCode(mixed $value): ?int
    {
        $status = filter_var($value, FILTER_VALIDATE_INT);

        return $status !== false && $status >= 200 && $status <= 599 ? $status : null;
    }

    /**
     * The body as text. A JSON body must be valid JSON; a single placeholder
     * that gives a list or object is sent as JSON.
     */
    protected function body(mixed $body, string $type): string|NodeResult
    {
        if ($body === null) {
            return '';
        }

        if (! is_string($body)) {
            return is_scalar($body) && $type !== 'json' ? (string) $body : (string) json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }

        if ($type === 'json' && trim($body) !== '') {
            json_decode($body);

            if (json_last_error() !== JSON_ERROR_NONE) {
                return NodeResult::fail(__('nodes.respond_to_webhook.json_body_is_not_valid', ['error' => json_last_error_msg()]), retryable: false);
            }
        }

        return $body;
    }

    /**
     * The headers to send: named ones as strings, without the refused ones,
     * and a Content-Type for the body type unless one was given.
     *
     * A header whose name is not a valid header name, or whose value has a
     * line break or is not text, fails the step: it cannot be sent.
     *
     * @param  array<int|string, mixed>  $headers
     * @return array<string, string>|NodeResult
     */
    protected function headers(array $headers, string $type): array|NodeResult
    {
        $sent = [];

        foreach ($headers as $name => $value) {
            $name = trim((string) $name);

            if ($name === '' || in_array(strtolower($name), WebhookResponses::REFUSED_HEADERS, true)) {
                continue;
            }

            $value = is_scalar($value) || $value === null ? (string) $value : (string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

            if (! preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/', $name) || preg_match('/[\r\n\0]/', $value) || ! mb_check_encoding($value, 'UTF-8')) {
                return NodeResult::fail(__('nodes.respond_to_webhook.header_cannot_be_sent', ['header' => $name]), retryable: false);
            }

            $sent[$name] = $value;
        }

        $hasType = array_any(array_keys($sent), fn (string $name) => strtolower($name) === 'content-type');

        if (! $hasType && isset(self::CONTENT_TYPES[$type])) {
            $sent['Content-Type'] = self::CONTENT_TYPES[$type];
        }

        return $sent;
    }
}
