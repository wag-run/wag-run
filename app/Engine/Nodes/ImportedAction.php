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
use App\Models\ApiAction;
use App\Models\DelegatedAccess;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * One action of an API imported from an OpenAPI file, as a node: its
 * parameters are the node's fields, and it sends one request.
 *
 * Every imported action is this one class, built from the action's
 * row, so its type, label, and fields come from that row, not from the class.
 */
class ImportedAction extends Node
{
    public function __construct(public readonly ApiAction $action) {}

    /**
     * The type every imported action shares as a class. A node's own type
     * is {@see ApiAction::nodeType()}.
     */
    public static function type(): string
    {
        return 'api.action';
    }

    public function label(): string
    {
        return $this->action->label;
    }

    public function description(): string
    {
        return (string) $this->action->description;
    }

    public function kind(): NodeKind
    {
        return NodeKind::Action;
    }

    public function category(): string
    {
        return $this->action->import->name;
    }

    public function icon(): string
    {
        return 'globe-alt';
    }

    public function inputs(): array
    {
        return $this->fields();
    }

    /**
     * The action's fields. Its trigger leaves delegated access out of the
     * credential's choices: a check nobody started has nobody to act as.
     *
     * @return list<Field>
     */
    public function fields(bool $withDelegatedAccess = true): array
    {
        $import = $this->action->import;
        $credentialTypes = $withDelegatedAccess ? $import->credentialTypes() : array_values(array_diff($import->credentialTypes(), [DelegatedAccess::CREDENTIAL_TYPE]));
        $fields = $import->auth ? [new Field('credential', __('imports.credential'), Field::CREDENTIAL, required: true, credentialTypes: $credentialTypes, description: __('imports.credential_help'))] : [];

        foreach ($this->action->inputs as $input) {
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
        return array_map(fn (array $output) => $this->outputFrom($output), $this->action->outputs);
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
        return [...parent::describe(), 'type' => $this->action->nodeType()];
    }

    public function execute(NodeContext $context): NodeResult
    {
        $request = app(ImportedRequest::class);
        $entryId = DelegatedAccess::idFromReference($context->input('credential'));

        try {
            $entry = $entryId !== null ? DelegatedAccess::query()->find($entryId) : null;

            if ($entry !== null) {
                $url = $request->url($this->action, fn (string $name) => $context->input($name));

                if (! $entry->allowsUrl($url)) {
                    return NodeResult::fail(__('delegated_access.errors.address_not_allowed', ['url' => $url]), retryable: false);
                }
            }

            $response = $request->send(
                $this->action,
                $context->workspace(),
                fn (string $name) => $context->input($name),
                $this->action->import->auth ? $context->credential($context->input('credential')) : null,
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
