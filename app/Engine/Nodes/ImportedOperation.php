<?php

namespace App\Engine\Nodes;

use App\Credentials\HttpAuthenticator;
use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Engine\RetryPolicy;
use App\Enums\NodeKind;
use App\Models\ApiOperation;
use App\Support\Redirects;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * One operation of an API imported from an OpenAPI file, as an action: its
 * parameters are the node's fields, and it sends one request.
 *
 * Every imported operation is this one class, built from the operation's
 * row, so its type, label, and fields come from that row, not from the class.
 *
 * Redirects are followed by {@see Redirects}, so the credential and the
 * operation's header parameters go only to the API's own host, and never
 * over plain HTTP when the API is on HTTPS.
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
        $import = $this->operation->import;

        if (trim($import->base_url) === '') {
            return NodeResult::fail(__('imports.no_base_url'), retryable: false);
        }

        $authenticate = fn (PendingRequest $request): PendingRequest => $request;

        if ($import->auth) {
            $credential = $context->credential($context->input('credential'));
            $type = $credential?->credentialType();

            if (! $credential) {
                return NodeResult::fail(__('imports.choose_a_credential'), retryable: false);
            }

            if (! $type instanceof HttpAuthenticator || $credential->type !== $import->auth['credential_type']) {
                return NodeResult::fail(__('imports.credential_unusable'), retryable: false);
            }

            $authenticate = fn (PendingRequest $request): PendingRequest => $type->authenticate($request, $credential->config);
        }

        try {
            [$url, $query, $headers, $options] = $this->requestParts($context, $import->base_url);

            [$response] = Redirects::follow(function (string $host, bool $trusted, bool $firstHop) use ($context, $authenticate, $query, $headers): PendingRequest {
                $request = Http::guarded($context->workspace())->timeout(30)->acceptJson();

                if ($firstHop && $query !== []) {
                    $request->withQueryParameters($query);
                }

                return $trusted ? $authenticate($request->withHeaders($headers)) : $request;
            }, $this->operation->method, $url, $options);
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
     * The address with its path filled in, the query, the headers, and the
     * body with its content type, from the node's inputs. The headers go
     * only to the API's own host; the body goes wherever a redirect that
     * keeps the method sends it.
     *
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, string>, 3: array<string, mixed>}
     *
     * @throws RuntimeException when a path parameter is empty or a JSON field isn't JSON
     */
    protected function requestParts(NodeContext $context, string $baseUrl): array
    {
        $path = $this->operation->path;
        $query = [];
        $headers = [];
        $body = [];
        $raw = null;

        foreach ($this->operation->inputs as $input) {
            $value = $context->input($input['name']);

            if ($input['type'] === 'json' && is_string($value) && trim($value) !== '') {
                $value = json_decode($value, true);

                if (json_last_error() !== JSON_ERROR_NONE) {
                    throw new RuntimeException(__('imports.invalid_json', ['field' => $input['label']]));
                }
            }

            $empty = $value === null || $value === '' || $value === [];

            match ($input['in']) {
                'path' => $empty
                    ? throw new RuntimeException(__('imports.missing_path_parameter', ['parameter' => $input['param']]))
                    : $path = str_replace('{'.$input['param'].'}', rawurlencode(is_scalar($value) ? (string) $value : (string) json_encode($value)), $path),
                'query' => $empty ? null : $query[$input['param']] = is_bool($value) ? ($value ? 'true' : 'false') : $value,
                'header' => $empty ? null : $headers[$input['param']] = is_scalar($value) ? (string) $value : (string) json_encode($value),
                'body' => $input['param'] === '' ? $raw = $value : ($empty && ! $input['required'] ? null : $body[$input['param']] = $value),
                default => null,
            };
        }

        $options = [];
        $contentType = $this->operation->body['content_type'] ?? null;

        if ($this->operation->body !== null) {
            if ($this->operation->body['mode'] === 'fields') {
                $options['json'] = $body;
            } elseif ($raw !== null && $raw !== '') {
                $options = is_string($raw) ? ['body' => $raw] : ['json' => $raw];
                $options['headers'] = ['Content-Type' => (string) $contentType];
            }
        }

        return [rtrim($baseUrl, '/').'/'.ltrim($path, '/'), $query, $headers, $options];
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
