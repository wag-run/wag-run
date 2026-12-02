<?php

namespace App\Support\McpOAuth;

use Illuminate\Http\Client\PendingRequest;
use Laravel\Mcp\Client\OAuth\DynamicClientRegistration;

/**
 * laravel/mcp's dynamic client registration, with the registration request
 * also passing the network guard with the workspace's allowlist.
 */
class GuardedRegistration extends DynamicClientRegistration
{
    public function __construct(protected GuardedDiscovery $guardedDiscovery)
    {
        parent::__construct($guardedDiscovery);
    }

    protected function oAuthRequest(): PendingRequest
    {
        return parent::oAuthRequest()->guarded($this->guardedDiscovery->workspace());
    }
}
