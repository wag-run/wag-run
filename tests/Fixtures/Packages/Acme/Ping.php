<?php

namespace Tests\Fixtures\Packages\Acme;

use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Enums\NodeKind;

/**
 * Answers with the subdomain of the Acme account it was given.
 */
class Ping extends Node
{
    public static function type(): string
    {
        return 'acme.ping';
    }

    public function label(): string
    {
        return 'Ping';
    }

    public function kind(): NodeKind
    {
        return NodeKind::Action;
    }

    public function category(): string
    {
        return 'Acme';
    }

    public function inputs(): array
    {
        return [new Field('credential', 'Acme account', Field::CREDENTIAL, required: true, credentialTypes: ['acme_account'])];
    }

    public function outputs(array $config = []): array
    {
        return [new Output('subdomain', 'Subdomain', 'string')];
    }

    public function execute(NodeContext $context): NodeResult
    {
        $credential = $context->credential($context->input('credential'));

        if (! $credential) {
            return NodeResult::fail('Choose an Acme account.', retryable: false);
        }

        return NodeResult::complete(['subdomain' => $credential->config['subdomain']]);
    }
}
