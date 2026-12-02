<?php

namespace App\Engine\Editor;

use Laravel\Mcp\Client\Primitives\Tool;
use stdClass;

/**
 * An MCP tool as the editor shows it: what it does, its parameters, and
 * arguments to start from, with a value of the right type for each
 * required parameter.
 */
class McpToolSchema
{
    /**
     * @return array{title: ?string, description: ?string, parameters: list<array{name: string, type: string, required: bool, description: ?string}>, example: string}
     */
    public static function describe(Tool $tool): array
    {
        $properties = is_array($tool->inputSchema['properties'] ?? null) ? $tool->inputSchema['properties'] : [];
        $required = array_values(array_filter((array) ($tool->inputSchema['required'] ?? []), is_string(...)));
        $parameters = [];
        $example = [];

        foreach ($properties as $name => $schema) {
            $schema = is_array($schema) ? $schema : [];
            $isRequired = in_array((string) $name, $required, true);

            $parameters[] = [
                'name' => (string) $name,
                'type' => static::typeOf($schema),
                'required' => $isRequired,
                'description' => is_string($schema['description'] ?? null) ? $schema['description'] : null,
            ];

            if ($isRequired) {
                $example[(string) $name] = static::exampleValue($schema);
            }
        }

        usort($parameters, fn (array $a, array $b) => [! $a['required'], $a['name']] <=> [! $b['required'], $b['name']]);

        return [
            'title' => $tool->title,
            'description' => $tool->description,
            'parameters' => $parameters,
            'example' => (string) json_encode($example === [] ? new stdClass : $example, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];
    }

    /**
     * A parameter's type in a few words, such as "string", "string[]", or "number | null".
     *
     * @param  array<string, mixed>  $schema
     */
    protected static function typeOf(array $schema): string
    {
        $type = $schema['type'] ?? null;

        if (is_array($type)) {
            return implode(' | ', array_filter($type, is_string(...)));
        }

        if (is_string($type)) {
            return $type === 'array' && is_string($schema['items']['type'] ?? null) ? "{$schema['items']['type']}[]" : $type;
        }

        $choices = $schema['anyOf'] ?? $schema['oneOf'] ?? null;

        if (is_array($choices) && $choices !== []) {
            return implode(' | ', array_unique(array_map(fn (mixed $choice) => static::typeOf(is_array($choice) ? $choice : []), $choices)));
        }

        return isset($schema['enum']) ? 'enum' : 'any';
    }

    /**
     * A value to start from: the parameter's default, its first allowed
     * value, or an empty value of its type.
     *
     * @param  array<string, mixed>  $schema
     */
    protected static function exampleValue(array $schema): mixed
    {
        if (array_key_exists('default', $schema)) {
            return $schema['default'];
        }

        if (is_array($schema['enum'] ?? null) && $schema['enum'] !== []) {
            return $schema['enum'][0];
        }

        $type = is_array($schema['type'] ?? null) ? ($schema['type'][0] ?? null) : ($schema['type'] ?? null);

        return match ($type) {
            'integer', 'number' => 0,
            'boolean' => false,
            'array' => [],
            'object' => new stdClass,
            'null' => null,
            default => '',
        };
    }
}
