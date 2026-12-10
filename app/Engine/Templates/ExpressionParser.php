<?php

namespace App\Engine\Templates;

use Symfony\Component\ExpressionLanguage\Node\Node;
use Symfony\Component\ExpressionLanguage\Parser;

/**
 * The ExpressionLanguage parser, which also reads what follows quoted text
 * or a number, so a helper can be called on one: 'a,b'.split(',') or
 * 3.14159.round(2). A whole number needs brackets, as in (42).string(),
 * because the dot after it reads as its decimal point.
 */
class ExpressionParser extends Parser
{
    public function parsePrimaryExpression(): Node
    {
        return $this->parsePostfixExpression(parent::parsePrimaryExpression());
    }
}
