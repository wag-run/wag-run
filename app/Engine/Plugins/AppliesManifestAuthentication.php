<?php

namespace App\Engine\Plugins;

use Illuminate\Http\Client\PendingRequest;

/**
 * Authenticates a request the way a plugin's manifest declares for one of
 * its credential types, filling {{field}} placeholders from the credential.
 */
trait AppliesManifestAuthentication
{
    /**
     * @param  array<string, mixed>  $authentication  the credential type's "authenticate"
     * @param  array<string, mixed>  $config
     */
    protected function applyAuthentication(PendingRequest $request, array $authentication, array $config): PendingRequest
    {
        return match ($authentication['type'] ?? null) {
            'header' => $request->withHeaders([$authentication['name'] => $this->fill($authentication['value'], $config)]),
            'query' => $request->withQueryParameters([$authentication['name'] => $this->fill($authentication['value'], $config)]),
            'basic' => $request->withBasicAuth($this->fill($authentication['username'], $config), $this->fill($authentication['password'], $config)),
            default => throw new InvalidPlugin([__('plugins.errors.unknown_scheme', ['scheme' => (string) ($authentication['name'] ?? $authentication['type'] ?? '')])]),
        };
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function fill(string $template, array $config): string
    {
        return (string) preg_replace_callback('/\{\{\s*([a-z0-9_]+)\s*\}\}/i', fn (array $match) => (string) ($config[$match[1]] ?? ''), $template);
    }
}
