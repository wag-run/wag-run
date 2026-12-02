<?php

namespace App\Engine\Nodes;

use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;
use App\Engine\ImportedRequest;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Engine\RetryPolicy;
use App\Enums\NodeKind;
use App\Models\ApiOperation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * One operation of an API imported from an OpenAPI file, as an action: its
 * parameters are the node's fields, and it sends one request.
 *
 * Every imported operation is this one class, built from the operation's
 * row, so its type, label, and fields come from that row, not from the class.
 */
class ImportedOperation extends Node
{
    public function __construct(public readonly ApiOperation $operation) {}

    /**
     * The type every imported operation shares as a class. A node's own type
     * is {@see ApiOperation::nodeType()}.
     */
    public static function type(): string
    {
        return 'api.operation';
    }

    public function label(): string
    {
        return $this->operation->label;
    }

    public function description(): string
    {
        return (string) $this->operation->description;
    }

    public function kind(): NodeKind
    {
        return NodeKind::Action;
    }

    public function category(): string
    {
        return $this->operation->import->name;
    }

    public function icon(): string
    {
        return 'globe-alt';
    }

    public function inputs(): array
    {
        $auth = $this->operation->import->auth;
        $fields = $auth ? [new Field('credential', __('imports.credential'), Field::CREDENTIAL, required: true, credentialTypes: [$auth['credential_type']], description: __('imports.credential_help'))] : [];

        foreach ($this->operation->inputs as $input) {
            $fields[] = new Field(
                $input['name'],
                $input['label'],
                match ($input['type']) {
                    'select' => Field::SELECT,
                    'boolean' => Field::BOOLEAN,
                    'json' => Field::JSON,
                    'textarea' => Field::TEXTAREA,
                    default => Field::TEXT,
                },
                required: $input['required'],
                description: $input['description'] ?? null,
                templated: $input['type'] !== 'boolean' && $input['type'] !== 'select',
                options: $input['options'] ?? [],
            );
        }

        return $fields;
    }

    public function outputs(array $config = []): array
    {
        return array_map(fn (array $output) => $this->outputFrom($output), $this->operation->outputs);
    }

    /**
     * @param  array<string, mixed>  $output
     */
    protected function outputFrom(array $output): Output
    {
        $type = in_array($output['type'] ?? null, ['string', 'number', 'boolean', 'object', 'array', 'file'], true) ? $output['type'] : 'any';

        return new Output(
            (string) $output['name'], (string) $output['label'], $type, $output['description'] ?? null,
            array_values(array_map(fn (array $child) => $this->outputFrom($child), (array) ($output['children'] ?? []))),
        );
    }

    public function describe(): array
    {
        return [...parent::describe(), 'type' => $this->operation->nodeType()];
    }

    public function execute(NodeContext $context): NodeResult
    {
        try {
            $response = app(ImportedRequest::class)->send(
                $this->operation,
                $context->workspace(),
                fn (string $name) => $context->input($name),
                $this->operation->import->auth ? $context->credential($context->input('credential')) : null,
            );
        } catch (ConnectionException $e) {
            return NodeResult::fail(__('imports.connection_failed', ['message' => $e->getMessage()]));
        } catch (RequestException $e) {
            return NodeResult::fail($e->getPrevious()?->getMessage() ?? $e->getMessage(), retryable: false);
        } catch (RuntimeException $e) {
            return NodeResult::fail($e->getMessage(), retryable: false);
        }

        $output = $this->output($response);

        if ($response->status() >= 400) {
            return NodeResult::fail(
                __('imports.answered', ['status' => $response->status(), 'reason' => $response->reason()]),
                retryable: RetryPolicy::isRetryableStatus($response->status()),
                output: $output,
            );
        }

        return NodeResult::complete($output);
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: mixed}
     */
    protected function output(Response $response): array
    {
        $headers = array_map(fn (array $values) => implode(', ', $values), $response->headers());
        $body = str_contains(strtolower((string) $response->header('Content-Type')), 'json') ? $response->json() : $response->body();

        return ['status' => $response->status(), 'headers' => $headers, 'body' => $body];
    }
}
