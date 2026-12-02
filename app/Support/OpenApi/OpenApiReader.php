<?php

namespace App\Support\OpenApi;

use App\Engine\Definitions\Output;
use cebe\openapi\ReferenceContext;
use cebe\openapi\spec\MediaType;
use cebe\openapi\spec\OpenApi;
use cebe\openapi\spec\Operation;
use cebe\openapi\spec\Parameter;
use cebe\openapi\spec\Reference;
use cebe\openapi\spec\Schema;
use cebe\openapi\spec\SecurityScheme;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Reads an OpenAPI 3.0 or 3.1 file, as JSON or YAML, into what an import
 * keeps: the API's name and address, how it authenticates, and each
 * operation as the inputs and outputs of a node.
 *
 * The file comes from whoever imports it, so it is read with limits: on its
 * size, on how many operations it has, and on how deep its schemas go. Only
 * references inside the file are followed; it can never make the app read
 * another file or address.
 *
 * @phpstan-type InputDefinition array{name: string, label: string, in: string, param: string, type: string, required: bool, options?: array<string, string>, description?: string}
 * @phpstan-type TriggerSettings array{list_path: string, id_path: string}
 * @phpstan-type OperationDefinition array{key: string, method: string, path: string, label: string, description: string|null, inputs: list<InputDefinition>, outputs: list<array<string, mixed>>, body: array{content_type: string, mode: string}|null, trigger: TriggerSettings|null}
 * @phpstan-type ReadApi array{name: string, base_url: string, auth: array<string, mixed>|null, operations: list<OperationDefinition>, warnings: list<string>}
 */
class OpenApiReader
{
    public const MAX_BYTES = 2 * 1024 * 1024;

    public const MAX_OPERATIONS = 500;

    /**
     * How many levels of a response's properties become outputs the data
     * picker offers. Deeper values are still in the output.
     */
    public const MAX_OUTPUT_DEPTH = 4;

    /**
     * Inputs an operation's own parameters can't take, because the node uses them.
     */
    protected const RESERVED_INPUTS = ['credential', 'newest_first', 'poll_minutes'];

    /**
     * Fields that usually identify an item in a list, in the order they are tried.
     */
    protected const ID_FIELDS = ['id', 'uuid', 'guid', 'key'];

    /**
     * Properties that usually hold the list in an answer that wraps it, in
     * the order they are tried when it has more than one list.
     */
    protected const LIST_FIELDS = ['data', 'items', 'results', 'records', 'entries'];

    /**
     * @var list<string>
     */
    protected array $warnings = [];

    /**
     * @return ReadApi
     *
     * @throws InvalidArgumentException when the file can't be imported, with a message that says why
     */
    public function read(string $document): array
    {
        $this->warnings = [];

        if (strlen($document) > self::MAX_BYTES) {
            throw new InvalidArgumentException(__('imports.too_large', ['limit' => self::MAX_BYTES / 1048576]));
        }

        $data = $this->decode($document);
        $this->checkVersion($data);
        $this->refuseOutsideReferences($data);

        try {
            $openApi = new OpenApi($data);
            $context = new ReferenceContext($openApi, 'file:///openapi.json');
            $context->allowedSchemes = [];
            $openApi->resolveReferences($context);
        } catch (Throwable $e) {
            throw new InvalidArgumentException(__('imports.unreadable', ['message' => $e->getMessage()]), previous: $e);
        }

        $operations = $this->operations($openApi);

        return [
            'name' => Str::limit(trim((string) ($openApi->info->title ?? '')) ?: __('imports.untitled'), 200, ''),
            'base_url' => $this->baseUrl($openApi),
            'auth' => $this->auth($openApi, $data),
            'operations' => $operations,
            'warnings' => $this->warnings,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function decode(string $document): array
    {
        $document = trim($document);

        try {
            $data = str_starts_with($document, '{')
                ? json_decode($document, true, 512, JSON_THROW_ON_ERROR)
                : Yaml::parse($document);
        } catch (ParseException|\JsonException $e) {
            throw new InvalidArgumentException(__('imports.unreadable', ['message' => $e->getMessage()]), previous: $e);
        }

        if (! is_array($data) || array_is_list($data)) {
            throw new InvalidArgumentException(__('imports.not_openapi'));
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function checkVersion(array $data): void
    {
        if (isset($data['swagger'])) {
            throw new InvalidArgumentException(__('imports.swagger_not_supported'));
        }

        if (! is_string($data['openapi'] ?? null) || ! preg_match('/^3\.[01]\.\d+$/', $data['openapi'])) {
            throw new InvalidArgumentException(__('imports.not_openapi'));
        }
    }

    /**
     * @param  array<mixed>  $data
     */
    protected function refuseOutsideReferences(array $data): void
    {
        foreach ($data as $key => $value) {
            if ($key === '$ref' && (! is_string($value) || ! str_starts_with($value, '#/'))) {
                throw new InvalidArgumentException(__('imports.outside_reference', ['reference' => is_string($value) ? $value : '?']));
            }

            if (is_array($value)) {
                $this->refuseOutsideReferences($value);
            }
        }
    }

    protected function baseUrl(OpenApi $openApi): string
    {
        $server = $openApi->servers[0] ?? null;
        $url = (string) ($server->url ?? '');

        foreach ($server->variables ?? [] as $name => $variable) {
            $url = str_replace('{'.$name.'}', (string) ($variable->default ?? ''), $url);
        }

        if (! preg_match('#^https?://[^/\s]+#i', $url)) {
            $this->warnings[] = __('imports.no_server');

            return '';
        }

        return rtrim($url, '/');
    }

    /**
     * How to authenticate, as the wag.run credential type that does it: the
     * first scheme the file requires that wag.run can do, or else the first
     * it defines.
     *
     * @param  array<string, mixed>  $data  the file as decoded, which keeps the order of its security requirements
     * @return array<string, mixed>|null
     */
    protected function auth(OpenApi $openApi, array $data): ?array
    {
        $schemes = $openApi->components->securitySchemes ?? [];

        if ($schemes === []) {
            return null;
        }

        $preferred = [];
        foreach ((array) ($data['security'] ?? []) as $requirement) {
            $preferred = [...$preferred, ...array_map(strval(...), array_keys((array) $requirement))];
        }

        $names = array_values(array_unique([...$preferred, ...array_keys($schemes)]));

        foreach ($names as $name) {
            $scheme = $schemes[$name] ?? null;

            if ($scheme instanceof SecurityScheme && ($auth = $this->credentialFor($scheme)) !== null) {
                return $auth;
            }
        }

        $this->warnings[] = __('imports.auth_not_supported');

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function credentialFor(SecurityScheme $scheme): ?array
    {
        return match (true) {
            $scheme->type === 'apiKey' && $scheme->in === 'header' => ['credential_type' => 'api_token', 'header' => (string) $scheme->name, 'prefix' => ''],
            $scheme->type === 'http' && strtolower((string) $scheme->scheme) === 'bearer' => ['credential_type' => 'api_token', 'header' => 'Authorization', 'prefix' => 'Bearer'],
            $scheme->type === 'http' && strtolower((string) $scheme->scheme) === 'basic' => ['credential_type' => 'http_basic'],
            $scheme->type === 'oauth2' && isset($scheme->flows->authorizationCode) => [
                'credential_type' => 'oauth2',
                'authorize_url' => (string) $scheme->flows->authorizationCode->authorizationUrl,
                'token_url' => (string) $scheme->flows->authorizationCode->tokenUrl,
                'scopes' => array_map(strval(...), array_keys((array) ($scheme->flows->authorizationCode->scopes ?? []))),
            ],
            default => null,
        };
    }

    /**
     * @return list<OperationDefinition>
     */
    protected function operations(OpenApi $openApi): array
    {
        $operations = [];
        $keys = [];

        foreach ($openApi->paths ?? [] as $path => $pathItem) {
            foreach ($pathItem->getOperations() as $method => $operation) {
                if (count($operations) >= self::MAX_OPERATIONS) {
                    throw new InvalidArgumentException(__('imports.too_many_operations', ['max' => self::MAX_OPERATIONS]));
                }

                $key = $this->uniqueKey($this->key($operation, $method, (string) $path), $keys);
                $keys[] = $key;
                [$inputs, $body] = $this->inputs([...($pathItem->parameters ?? []), ...($operation->parameters ?? [])], $operation, (string) $path);

                $operations[] = [
                    'key' => $key,
                    'method' => strtoupper($method),
                    'path' => (string) $path,
                    'label' => $this->label($operation, $method, (string) $path),
                    'description' => trim((string) ($operation->description ?: $operation->summary)) ?: null,
                    'inputs' => $inputs,
                    'outputs' => $this->outputs($operation),
                    'body' => $body,
                    'trigger' => strtolower($method) === 'get' ? $this->trigger($operation) : null,
                ];
            }
        }

        return $operations;
    }

    protected function key(Operation $operation, string $method, string $path): string
    {
        $source = (string) ($operation->operationId ?: $method.' '.$path);
        $key = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(Str::snake($source))), '_');

        return Str::limit($key ?: strtolower($method), 90, '');
    }

    /**
     * @param  list<string>  $taken
     */
    protected function uniqueKey(string $key, array $taken): string
    {
        $unique = $key;

        for ($n = 2; in_array($unique, $taken, true); $n++) {
            $unique = "{$key}_{$n}";
        }

        return $unique;
    }

    protected function label(Operation $operation, string $method, string $path): string
    {
        $label = trim((string) $operation->summary)
            ?: ($operation->operationId ? Str::ucfirst(Str::lower(Str::headline((string) $operation->operationId))) : strtoupper($method).' '.$path);

        return Str::limit($label, 200);
    }

    /**
     * The operation's parameters and body as node inputs, and how the body is sent.
     *
     * @param  array<int, Parameter|Reference>  $parameters
     * @return array{0: list<InputDefinition>, 1: array{content_type: string, mode: string}|null}
     */
    protected function inputs(array $parameters, Operation $operation, string $path): array
    {
        $inputs = [];
        $byParameter = [];

        foreach ($parameters as $parameter) {
            if (! $parameter instanceof Parameter) {
                continue;
            }

            if (! in_array($parameter->in, ['path', 'query', 'header'], true)) {
                $this->warnings[] = __('imports.parameter_skipped', ['parameter' => $parameter->name, 'path' => $path]);

                continue;
            }

            // An operation's parameter replaces the path's one of the same name and place.
            $byParameter[$parameter->in.':'.$parameter->name] = $parameter;
        }

        foreach ($byParameter as $parameter) {
            $inputs[] = $this->input(
                $parameter->name, $parameter->in, $parameter->schema instanceof Schema ? $parameter->schema : null,
                $parameter->in === 'path' || (bool) $parameter->required, (string) $parameter->description, $inputs,
            );
        }

        $body = null;
        $requestBody = $operation->requestBody;

        if ($requestBody !== null && ! $requestBody instanceof Reference && ($requestBody->content ?? []) !== []) {
            [$contentType, $media] = $this->preferredContent($requestBody->content);
            $schema = $media?->schema instanceof Schema ? $media->schema : null;

            if ($this->isJson($contentType) && $schema !== null && $this->isFlatObject($schema)) {
                $body = ['content_type' => $contentType, 'mode' => 'fields'];

                foreach ($schema->properties as $name => $property) {
                    $inputs[] = $this->input((string) $name, 'body', $property instanceof Schema ? $property : null, in_array($name, $schema->required ?? [], true), (string) ($property->description ?? ''), $inputs);
                }
            } else {
                $body = ['content_type' => $contentType, 'mode' => 'raw'];
                $inputs[] = [
                    'name' => $this->uniqueName('body', $inputs), 'label' => __('imports.body'), 'in' => 'body', 'param' => '',
                    'type' => $this->isJson($contentType) ? 'json' : 'textarea', 'required' => (bool) $requestBody->required,
                    'description' => __('imports.body_help', ['type' => $contentType]),
                ];
            }
        }

        return [$inputs, $body];
    }

    /**
     * @param  list<InputDefinition>  $inputs  the inputs so far, whose names this one must not repeat
     * @return InputDefinition
     */
    protected function input(string $param, string $in, ?Schema $schema, bool $required, string $description, array $inputs): array
    {
        $type = $this->schemaType($schema);
        $input = [
            'name' => $this->uniqueName($param, $inputs, $in),
            'label' => Str::limit($in === 'header' ? $param : Str::ucfirst(Str::lower(Str::headline($param))), 100),
            'in' => $in,
            'param' => $param,
            'type' => match (true) {
                $schema !== null && ! empty($schema->enum) => 'select',
                $type === 'boolean' => 'boolean',
                in_array($type, ['object', 'array'], true) => 'json',
                default => 'text',
            },
            'required' => $required,
        ];

        if ($input['type'] === 'select') {
            $values = array_map(fn (mixed $value): string => is_scalar($value) ? (string) $value : (string) json_encode($value), array_slice((array) $schema?->enum, 0, 200));
            $input['options'] = array_combine($values, $values);
        }

        if (trim($description) !== '') {
            $input['description'] = Str::limit(trim($description), 500);
        }

        return $input;
    }

    /**
     * A field name made of the parameter's name, with the place it goes in
     * front of it when another input already has it.
     *
     * @param  list<array{name: string}>  $inputs
     */
    protected function uniqueName(string $param, array $inputs, string $in = ''): string
    {
        $taken = [...array_column($inputs, 'name'), ...self::RESERVED_INPUTS];
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($param)), '_') ?: 'value';
        $name = in_array($base, $taken, true) && $in !== '' ? "{$in}_{$base}" : $base;

        for ($n = 2, $candidate = $name; in_array($candidate, $taken, true); $n++) {
            $candidate = "{$name}_{$n}";
        }

        return Str::limit($candidate, 64, '');
    }

    /**
     * @param  array<string, MediaType>  $content
     * @return array{0: string, 1: MediaType|null}
     */
    protected function preferredContent(array $content): array
    {
        foreach ($content as $type => $media) {
            if ($this->isJson((string) $type)) {
                return [(string) $type, $media];
            }
        }

        $type = (string) array_key_first($content);

        return [$type, $content[$type]];
    }

    protected function isJson(string $contentType): bool
    {
        return (bool) preg_match('#^application/([a-z0-9.+-]*\+)?json\b#i', $contentType);
    }

    /**
     * An object whose properties are all plain values, which the editor can
     * show as one field each.
     */
    protected function isFlatObject(Schema $schema): bool
    {
        if ($this->schemaType($schema) !== 'object' || ($schema->properties ?? []) === [] || count($schema->properties) > 50) {
            return false;
        }

        foreach ($schema->properties as $property) {
            if (! $property instanceof Schema || in_array($this->schemaType($property), ['object', 'array'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The schema's type, the first that isn't null when 3.1 gives several.
     */
    protected function schemaType(?Schema $schema): ?string
    {
        $type = $schema?->type;

        if (is_array($type)) {
            $type = array_values(array_diff($type, ['null']))[0] ?? null;
        }

        if ($type === null && $schema !== null && ($schema->properties ?? []) !== []) {
            return 'object';
        }

        return is_string($type) ? $type : null;
    }

    /**
     * What the node outputs: the status, the headers, and the body as the
     * first successful response describes it.
     *
     * @return list<array<string, mixed>>
     */
    protected function outputs(Operation $operation): array
    {
        $schema = $this->responseSchema($operation);

        return [
            (new Output('status', __('imports.status'), 'number'))->toArray(),
            (new Output('headers', __('imports.headers'), 'object'))->toArray(),
            $this->output('body', __('imports.response_body'), $schema, 0)->toArray(),
        ];
    }

    protected function output(string $name, string $label, ?Schema $schema, int $depth): Output
    {
        $type = match ($this->schemaType($schema)) {
            'string' => 'string',
            'integer', 'number' => 'number',
            'boolean' => 'boolean',
            'object' => 'object',
            'array' => 'array',
            default => 'any',
        };

        $children = [];

        if ($schema !== null && $depth < self::MAX_OUTPUT_DEPTH) {
            $properties = $type === 'array' && $schema->items instanceof Schema ? ($schema->items->properties ?? []) : ($schema->properties ?? []);

            foreach (array_slice($properties, 0, 100, true) as $property => $child) {
                $children[] = $this->output((string) $property, Str::limit((string) $property, 100), $child instanceof Schema ? $child : null, $depth + 1);
            }
        }

        return new Output($name, $label, $type, $schema?->description ? Str::limit((string) $schema->description, 300) : null, $children);
    }

    /**
     * The schema of the first successful response's body, if it has one.
     */
    protected function responseSchema(Operation $operation): ?Schema
    {
        foreach ($operation->responses ?? [] as $status => $response) {
            if ((preg_match('/^2(\d\d|XX)$/i', (string) $status) || $status === 'default') && ($response->content ?? []) !== []) {
                [, $media] = $this->preferredContent($response->content);

                return $media?->schema instanceof Schema ? $media->schema : null;
            }
        }

        return null;
    }

    /**
     * Where the list is in a GET operation's answer and which field
     * identifies an item, for a trigger that checks it for new items: from
     * the file's x-wag-trigger extension ({"list": "data", "id": "id"}), or
     * guessed from the response's schema. The ID is empty when no field
     * looks like one. Null when the answer doesn't look like a list.
     *
     * @return array{list_path: string, id_path: string}|null
     */
    protected function trigger(Operation $operation): ?array
    {
        $extension = $operation->getExtensions()['x-wag-trigger'] ?? null;

        if (is_array($extension) && is_string($extension['id'] ?? null) && trim($extension['id']) !== '') {
            return [
                'list_path' => Str::limit(trim(is_string($extension['list'] ?? null) ? $extension['list'] : ''), 200, ''),
                'id_path' => Str::limit(trim($extension['id']), 200, ''),
            ];
        }

        $schema = $this->responseSchema($operation);
        [$listPath, $items] = match ($this->schemaType($schema)) {
            'array' => ['', $schema?->items instanceof Schema ? $schema->items : null],
            'object' => $this->wrappedList($schema),
            default => [null, null],
        };

        if ($listPath === null) {
            return null;
        }

        $properties = $items instanceof Schema ? array_keys($items->properties ?? []) : [];
        $id = array_values(array_intersect(self::ID_FIELDS, array_map('strval', $properties)))[0] ?? '';

        return ['list_path' => $listPath, 'id_path' => $id];
    }

    /**
     * The property of an object answer that holds its list of objects, and
     * the schema of the list's items: the first with one of the usual names,
     * or else the only one, unless the object has an ID of its own. An object
     * with an ID is a single item, such as a pet with a list of tags.
     *
     * @return array{0: string|null, 1: Schema|null}
     */
    protected function wrappedList(?Schema $schema): array
    {
        $lists = [];

        foreach ($schema->properties ?? [] as $name => $property) {
            if ($property instanceof Schema && $this->schemaType($property) === 'array' && $property->items instanceof Schema && $this->schemaType($property->items) === 'object') {
                $lists[(string) $name] = $property->items;
            }
        }

        $hasOwnId = array_intersect(self::ID_FIELDS, array_map('strval', array_keys($schema->properties ?? []))) !== [];
        $name = array_values(array_intersect(self::LIST_FIELDS, array_keys($lists)))[0]
            ?? (count($lists) === 1 && ! $hasOwnId ? array_key_first($lists) : null);

        return $name === null ? [null, null] : [$name, $lists[$name]];
    }
}
