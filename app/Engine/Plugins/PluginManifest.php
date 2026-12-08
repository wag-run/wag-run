<?php

namespace App\Engine\Plugins;

use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;

/**
 * A plugin's wag.json: its nodes, triggers, and credential types, and the
 * permissions it asks for. The editor reads node definitions from here
 * alone; plugin code never runs to list them.
 *
 * A plugin's node and trigger types are "<name>:<key>", such as
 * "@acme/wag-nodes:create_ticket", and its credential types are named the
 * same way, so two plugins never share one.
 */
final readonly class PluginManifest
{
    public const VERSION = 1;

    /**
     * The newest contract (SDK major version) this install runs.
     */
    public const SDK = 1;

    /**
     * Built-in credential types a plugin may ask to use, besides its own.
     * Each authenticates a request without the plugin seeing the secret:
     * oauth2 sends a connection's access token, refreshed when it expires.
     */
    public const BUILT_IN_CREDENTIAL_TYPES = ['api_token', 'http_basic', 'oauth2'];

    public const FIELD_TYPES = [
        Field::TEXT, Field::TEXTAREA, Field::NUMBER, Field::BOOLEAN, Field::SELECT, Field::JSON, Field::LIST,
        Field::KEY_VALUE, Field::CREDENTIAL, Field::DURATION, Field::CRON, Field::TIMEZONE,
    ];

    public const OUTPUT_TYPES = ['string', 'number', 'boolean', 'object', 'array', 'file', 'any'];

    public const AUTHENTICATIONS = ['header', 'query', 'basic'];

    /**
     * Request-signing schemes, such as AWS SigV4, that the host applies by
     * name. None is built yet; a plugin that asks for one is refused until
     * it is.
     *
     * @return list<string>
     */
    public static function signingSchemes(): array
    {
        return [];
    }

    private const NAME = '/^(@[a-z0-9-~][a-z0-9-._~]*\/)?[a-z0-9-~][a-z0-9-._~]*$/';

    private const SEMVER = '/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?(\+[0-9A-Za-z.-]+)?$/';

    private const KEY = '/^[a-z][a-z0-9_]*$/';

    private const HOST = '/^(\*\.)?([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,62}$/';

    /**
     * @param  array<string, mixed>  $data  the manifest as decoded, already checked
     */
    private function __construct(public array $data) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidPlugin listing every problem found
     */
    public static function fromArray(array $data): self
    {
        $problems = (new ManifestChecker)->check($data);

        if ($problems !== []) {
            throw new InvalidPlugin($problems);
        }

        return new self($data);
    }

    /**
     * @throws InvalidPlugin
     */
    public static function fromFile(string $path): self
    {
        $contents = @file_get_contents($path);
        $data = is_string($contents) ? json_decode($contents, true) : null;

        if (! is_array($data)) {
            throw new InvalidPlugin([__('plugins.errors.no_manifest')]);
        }

        return self::fromArray($data);
    }

    public function name(): string
    {
        return $this->data['name'];
    }

    public function version(): string
    {
        return $this->data['version'];
    }

    public function label(): string
    {
        return $this->data['label'];
    }

    public function description(): string
    {
        return (string) ($this->data['description'] ?? '');
    }

    public function sdk(): string
    {
        return (string) $this->data['sdk'];
    }

    /**
     * The bundle's path inside the plugin's folder.
     */
    public function main(): string
    {
        return $this->data['main'];
    }

    /**
     * @return array{hosts: list<string>, credential_types: list<string>}
     */
    public function permissions(): array
    {
        return [
            'hosts' => array_values($this->data['permissions']['hosts'] ?? []),
            'credential_types' => array_values($this->data['permissions']['credential_types'] ?? []),
        ];
    }

    /**
     * The node or trigger type for one of this plugin's keys.
     */
    public function type(string $key): string
    {
        return "{$this->name()}:{$key}";
    }

    /**
     * A credential type's key as the app knows it: the plugin's own types
     * are qualified with its name; built-in types keep theirs.
     */
    public function credentialTypeKey(string $key): string
    {
        return in_array($key, self::BUILT_IN_CREDENTIAL_TYPES, true) ? $key : $this->type($key);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function nodes(): array
    {
        return array_values($this->data['nodes'] ?? []);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function triggers(): array
    {
        return array_values($this->data['triggers'] ?? []);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function credentials(): array
    {
        return array_values($this->data['credentials'] ?? []);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function node(string $key): ?array
    {
        return collect($this->nodes())->firstWhere('key', $key);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function trigger(string $key): ?array
    {
        return collect($this->triggers())->firstWhere('key', $key);
    }

    /**
     * @param  list<array<string, mixed>>  $definitions
     * @return list<Field>
     */
    public function fields(array $definitions): array
    {
        return array_map(fn (array $field) => new Field(
            $field['name'],
            $field['label'],
            $field['type'],
            required: (bool) ($field['required'] ?? false),
            default: $field['default'] ?? null,
            description: $field['description'] ?? null,
            templated: (bool) ($field['templated'] ?? false),
            options: (array) ($field['options'] ?? []),
            credentialTypes: array_values(array_map($this->credentialTypeKey(...), (array) ($field['credential_types'] ?? []))),
            fields: $this->fields(array_values((array) ($field['fields'] ?? []))),
            visibleWhen: (array) ($field['visible_when'] ?? []),
            jsonWhen: (array) ($field['json_when'] ?? []),
            optionsWhen: (array) ($field['options_when'] ?? []),
            foldRows: (bool) ($field['fold_rows'] ?? false),
            addLabel: $field['add_label'] ?? null,
        ), $definitions);
    }

    /**
     * @param  list<array<string, mixed>>  $definitions
     * @return list<Output>
     */
    public function outputs(array $definitions): array
    {
        return array_map(fn (array $output) => new Output(
            $output['name'],
            $output['label'],
            $output['type'],
            $output['description'] ?? null,
            $this->outputs(array_values((array) ($output['children'] ?? []))),
        ), $definitions);
    }

    /**
     * The checks fromArray() runs, kept apart so the rules read in one place.
     *
     * @internal
     *
     * @return array{name: string, semver: string, key: string, host: string}
     */
    public static function patterns(): array
    {
        return ['name' => self::NAME, 'semver' => self::SEMVER, 'key' => self::KEY, 'host' => self::HOST];
    }
}
