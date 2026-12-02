<?php

namespace Tests\Fixtures\Packages\Acme;

use App\Engine\NodePackage;

/**
 * Stands in for the service provider of a node package installed with
 * Composer, which Laravel discovers and boots before the app's own.
 */
class AcmeServiceProvider extends NodePackage
{
    public function name(): string
    {
        return 'acme/wag-nodes';
    }

    public function nodes(): array
    {
        return [Ping::class];
    }

    public function credentialTypes(): array
    {
        return [new AcmeAccount];
    }
}
