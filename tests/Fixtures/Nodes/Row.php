<?php

namespace Tests\Fixtures\Nodes;

use App\Engine\Definitions\Field;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Enums\NodeKind;

/**
 * Takes a templated list of values, as a node that adds a spreadsheet row does.
 */
class Row extends Node
{
    public static function type(): string
    {
        return 'test.row';
    }

    public function label(): string
    {
        return 'Row';
    }

    public function kind(): NodeKind
    {
        return NodeKind::Action;
    }

    public function inputs(): array
    {
        return [
            new Field('values', 'Values', Field::LIST, templated: true, default: [['value' => '']], fields: [
                new Field('value', 'Value', Field::TEXT),
            ]),
        ];
    }

    public function execute(NodeContext $context): NodeResult
    {
        return NodeResult::complete(['values' => $context->input('values')]);
    }
}
