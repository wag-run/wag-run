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
    use AppliesManifestAuthentication;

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
        return self::manifestFields($this->definition);
    }

    public function authenticate(PendingRequest $request, array $config): PendingRequest
    {
        return $this->applyAuthentication($request, (array) $this->definition['authenticate'], $config);
    }

    /**
     * The credential's fields as the manifest declares them.
     *
     * @param  array<string, mixed>  $definition
     * @return list<CredentialField>
     */
    public static function manifestFields(array $definition): array
    {
        return array_map(fn (array $field) => match (true) {
            (bool) ($field['secret'] ?? false) => CredentialField::secret($field['name'], $field['label'], (bool) ($field['required'] ?? true), $field['help'] ?? null),
            ($field['type'] ?? 'text') === 'url' => CredentialField::url($field['name'], $field['label'], (bool) ($field['required'] ?? false), $field['help'] ?? null),
            default => CredentialField::text($field['name'], $field['label'], (bool) ($field['required'] ?? true), $field['default'] ?? null, $field['help'] ?? null),
        }, array_values((array) ($definition['fields'] ?? [])));
    }

    /**
     * The credential type a plugin's manifest declares: one people fill in,
     * or one connected through OAuth 2.0.
     *
     * @param  array<string, mixed>  $definition  one of the manifest's credentials
     */
    public static function make(PluginManifest $manifest, array $definition): CredentialType
    {
        return ($definition['kind'] ?? 'fields') === 'oauth2'
            ? new PluginOAuthCredentialType($manifest, $definition)
            : new self($manifest, $definition);
    }
}
