<?php

namespace Tests\Fixtures\Packages\Acme;

use App\Credentials\CredentialTypeRegistry;
use App\Engine\NodeRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * Stands in for the service provider of a custom node package installed
 * with Composer, which Laravel discovers and boots before the app's own.
 */
class AcmeServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->make(NodeRegistry::class)->register(Ping::class);
        $this->app->make(CredentialTypeRegistry::class)->register(new AcmeAccount);
    }
}
