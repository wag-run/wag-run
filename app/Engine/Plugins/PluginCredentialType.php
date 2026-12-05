<?php

namespace App\Engine\Plugins;

use App\Credentials\CredentialField;
use App\Credentials\CredentialType;
use App\Credentials\HttpAuthenticator;
use Illuminate\Http\Client\PendingRequest;

/**
 * A credential type a plugin declares in its manifest, as data: the fields
 * people fill in and how a request is authenticated with them. PHP applies
 * the authentication, so the plugin never sees the values.
 */
class PluginCredentialType extends CredentialType implements HttpAuthenticator
{
    /**
     * @param  array<string, mixed>  $definition  one of the manifest's credentials
     */
    public function __construct(public readonly PluginManifest $manifest, public readonly array $definition) {}

    public function key(): string
    {
        return $this->manifest->type($this->definition['key']);
    }

    public function label(): string
    {
        return $this->definition['label'];
    }

    public function description(): string
    {
        return (string) ($this->definition['description'] ?? '');
    }

    public function fields(): array
    {
        return array_map(fn (array $field) => match (true) {
            (bool) ($field['secret'] ?? false) => CredentialField::secret($field['name'], $field['label'], (bool) ($field['required'] ?? true), $field['help'] ?? null),
            ($field['type'] ?? 'text') === 'url' => CredentialField::url($field['name'], $field['label'], (bool) ($field['required'] ?? false), $field['help'] ?? null),
            default => CredentialField::text($field['name'], $field['label'], (bool) ($field['required'] ?? true), $field['default'] ?? null, $field['help'] ?? null),
        }, array_values((array) ($this->definition['fields'] ?? [])));
    }

    public function authenticate(PendingRequest $request, array $config): PendingRequest
    {
        $authentication = (array) $this->definition['authenticate'];

        return match ($authentication['type']) {
            'header' => $request->withHeaders([$authentication['name'] => $this->fill($authentication['value'], $config)]),
            'query' => $request->withQueryParameters([$authentication['name'] => $this->fill($authentication['value'], $config)]),
            'basic' => $request->withBasicAuth($this->fill($authentication['username'], $config), $this->fill($authentication['password'], $config)),
            default => throw new InvalidPlugin([__('plugins.errors.unknown_scheme', ['scheme' => (string) ($authentication['name'] ?? $authentication['type'])])]),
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
