<?php

namespace App\Engine\Nodes\Actions;

use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Engine\Templates\DataBag;
use App\Engine\Templates\TemplateError;
use App\Enums\NodeKind;

/**
 * Turns each item of a list into a new object with the fields listed, such
 * as id from {{ item.id }} and email from {{ item.user.email.lower() }}.
 * Each field's value is worked out once per item, with "item" set to the
 * item and "index" to its position; a single placeholder keeps its type.
 * Inside a For each, the loop's own item is still loop.item.
 */
class Map extends Node
{
    public static function type(): string
    {
        return 'core.map';
    }

    public function label(): string
    {
        return __('nodes.map.map');
    }

    public function description(): string
    {
        return __('nodes.map.turns_each_item_of_an');
    }

    public function kind(): NodeKind
    {
        return NodeKind::Action;
    }

    public function category(): string
    {
        return __('nodes.compose.data');
    }

    public function icon(): string
    {
        return 'arrows-right-left';
    }

    public function inputs(): array
    {
        return [
            new Field('items', __('nodes.filter.list'), Field::TEXT, required: true, templated: true, description: __('nodes.filter.one_placeholder_for_a_list')),
            new Field('fields', __('nodes.map.fields'), Field::KEY_VALUE, required: true, description: __('nodes.map.fields_help'), eachItemOf: 'items'),
        ];
    }

    public function configProblems(array $config): array
    {
        $items = trim((string) ($config['items'] ?? ''));

        return $items !== '' && ! Conditional::isOnePlaceholder($items) ? [__('nodes.filter.list_must_be_one_placeholder')] : [];
    }

    public function outputs(array $config = []): array
    {
        return [
            new Output('items', __('nodes.map.the_new_items'), 'array'),
            new Output('count', __('nodes.map.how_many_items'), 'number'),
        ];
    }

    public function execute(NodeContext $context): NodeResult
    {
        $items = $context->input('items');

        if (! is_array($items) || ! array_is_list($items)) {
            return NodeResult::fail(__('nodes.map.list_is_not_a_list', ['type' => is_array($items) ? __('nodes.filter.an_object') : get_debug_type($items)]), retryable: false);
        }

        $fields = (array) $context->config('fields', []);
        $mapped = [];

        foreach ($items as $index => $item) {
            $object = [];

            foreach ($fields as $key => $template) {
                try {
                    $object[(string) $key] = DataBag::unwrap($context->render((string) $template, ['item' => $item, 'index' => $index]));
                } catch (TemplateError $error) {
                    return NodeResult::fail(__('nodes.filter.item_index_message', ['index' => $index, 'message' => $error->getMessage()]), retryable: false);
                }
            }

            $mapped[] = $object;
        }

        return NodeResult::complete(['items' => $mapped, 'count' => count($mapped)]);
    }
}
