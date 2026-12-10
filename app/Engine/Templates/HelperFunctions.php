<?php

namespace App\Engine\Templates;

/**
 * The helper functions placeholders can call, grouped the way the docs
 * group them, with how each is called: on the value it works on, as in
 * text.upper(), or on its own, as in now(). The data picker lists them, so
 * a helper added to SafeExpressionLanguage belongs here too.
 */
class HelperFunctions
{
    /**
     * How each helper is called, by category.
     *
     * @var array<string, array<string, string>>
     */
    public const SIGNATURES = [
        'text' => [
            'lower' => 'text.lower()',
            'upper' => 'text.upper()',
            'capitalize' => 'text.capitalize()',
            'title' => 'text.title()',
            'trim' => 'text.trim()',
            'replace' => 'text.replace(search, with)',
            'split' => 'text.split(separator, limit)',
            'slug' => 'text.slug()',
            'format' => 'pattern.format(values…)',
            'escape' => 'text.escape()',
            'strip_tags' => 'text.strip_tags()',
            'url_encode' => 'value.url_encode()',
        ],
        'numbers' => [
            'int' => 'value.int()',
            'float' => 'value.float()',
            'round' => 'number.round(decimals)',
            'abs' => 'number.abs()',
            'min' => 'a.min(b, …)',
            'max' => 'a.max(b, …)',
            'number_format' => 'number.number_format(decimals, point, thousands)',
        ],
        'lists' => [
            'length' => 'value.length()',
            'first' => 'list.first()',
            'last' => 'list.last()',
            'slice' => 'list.slice(start, length)',
            'join' => 'list.join(glue)',
            'column' => 'list.column(key)',
            'sum' => 'list.sum()',
            'sort' => 'list.sort()',
            'reverse' => 'list.reverse()',
            'unique' => 'list.unique()',
            'merge' => 'a.merge(b)',
            'keys' => 'object.keys()',
            'values' => 'object.values()',
            'empty' => 'value.empty()',
            'default' => 'value.default(fallback)',
        ],
        'dates' => [
            'now' => 'now()',
            'date' => 'value.date(format, timezone)',
            'add_days' => 'value.add_days(days)',
            'timestamp' => 'value.timestamp()',
        ],
        'encoding' => [
            'json_encode' => 'value.json_encode()',
            'json_decode' => 'text.json_decode()',
            'string' => 'value.string()',
            'base64_encode' => 'text.base64_encode()',
            'base64_decode' => 'text.base64_decode()',
            'sha256' => 'text.sha256()',
        ],
        'files' => [
            'text' => 'file.text()',
            'base64' => 'file.base64()',
        ],
    ];

    /**
     * The helpers for the data picker, by category, each with its name,
     * how it is called, whether that is on a value, whether it takes
     * anything between its parentheses, and what it does.
     *
     * @return list<array{label: string, items: list<array{name: string, signature: string, on_value: bool, takes_arguments: bool, description: string}>}>
     */
    public static function catalog(): array
    {
        $groups = [];

        foreach (self::SIGNATURES as $category => $functions) {
            $items = [];

            foreach ($functions as $name => $signature) {
                $items[] = [
                    'name' => $name,
                    'signature' => $signature,
                    'on_value' => str_contains($signature, ".{$name}("),
                    'takes_arguments' => ! str_ends_with($signature, '()'),
                    'description' => __("engine.functions.{$name}"),
                ];
            }

            $groups[] = ['label' => __("engine.function_categories.{$category}"), 'items' => $items];
        }

        return $groups;
    }

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_merge(...array_values(array_map(array_keys(...), self::SIGNATURES)));
    }
}
