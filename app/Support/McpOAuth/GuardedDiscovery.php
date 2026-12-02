<?php

namespace App\Support\McpOAuth;

use App\Models\Workspace;
use Illuminate\Http\Client\PendingRequest;
use Laravel\Mcp\Client\OAuth\AuthServerDiscovery;

/**
 * laravel/mcp's OAuth discovery for an MCP server, with every request it
 * sends also passing the network guard with the workspace's allowlist.
 */
class GuardedDiscovery extends AuthServerDiscovery
{
    public function __construct(protected Workspace $workspace) {}

    public function workspace(): Workspace
    {
        return $this->workspace;
    }

    protected function oAuthRequest(): PendingRequest
    {
        return parent::oAuthRequest()->guarded($this->workspace);
    }
}
