<?php

namespace App\Engine\Plugins;

/**
 * Checks a decoded wag.json against the manifest format, collecting every
 * problem rather than stopping at the first, so an author sees them all.
 */
class ManifestChecker
{
    /**
     * @var list<string>
     */
    protected array $problems = [];

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    public function check(array $data): array
    {
        $this->problems = [];
        $patterns = PluginManifest::patterns();

        if (($data['manifest'] ?? null) !== PluginManifest::VERSION) {
            $this->problem('manifest', 'must_be_version', ['version' => PluginManifest::VERSION]);
        }

        $this->string($data, 'name', $patterns['name'], 214);
        $this->string($data, 'version', $patterns['semver'], 64);
        $this->string($data, 'label', null, 255);

        $sdk = $data['sdk'] ?? null;

        if (! is_string($sdk) || ! ctype_digit($sdk)) {
            $this->problem('sdk', 'sdk_format');
        } elseif ((int) $sdk > PluginManifest::SDK) {
            $this->problems[] = __('plugins.errors.sdk_too_new', ['sdk' => $sdk, 'supported' => PluginManifest::SDK]);
        }

        $main = $data['main'] ?? null;

        if (! is_string($main) || str_contains($main, '..') || str_starts_with($main, '/') || ! preg_match('/\.m?js$/', $main)) {
            $this->problem('main', 'main_format');
        }

        $permissions = $data['permissions'] ?? null;
        $hosts = is_array($permissions) && is_array($permissions['hosts'] ?? null) ? $permissions['hosts'] : null;
        $credentialTypes = is_array($permissions) && is_array($permissions['credential_types'] ?? null) ? $permissions['credential_types'] : null;

        if ($hosts === null || ! array_is_list($hosts)) {
            $this->problem('permissions.hosts', 'must_be_list');
        } else {
            foreach ($hosts as $host) {
                if (! is_string($host) || ! preg_match($patterns['host'], $host)) {
                    $this->problem('permissions.hosts', 'host_format', ['value' => json_encode($host)]);
                }
            }
        }

        if ($credentialTypes === null || ! array_is_list($credentialTypes)) {
            $this->problem('permissions.credential_types', 'must_be_list');
            $credentialTypes = [];
        }

        $own = [];

        foreach ($this->list($data, 'credentials') as $index => $credential) {
            $own[] = $this->credential($credential, "credentials.{$index}", $credentialTypes, $hosts !== null && array_is_list($hosts) ? $hosts : []);
        }

        foreach ($credentialTypes as $type) {
            if (! in_array($type, $own, true) && ! in_array($type, PluginManifest::BUILT_IN_CREDENTIAL_TYPES, true)) {
                $this->problem('permissions.credential_types', 'unknown_credential_type', ['type' => (string) json_encode($type)]);
            }
        }

        $keys = [];

        foreach (['nodes', 'triggers'] as $group) {
            foreach ($this->list($data, $group) as $index => $node) {
                $path = "{$group}.{$index}";

                if (! is_array($node)) {
                    $this->problem($path, 'must_be_object');

                    continue;
                }

                $this->string($node, 'key', $patterns['key'], 100, $path);
                $this->string($node, 'label', null, 255, $path);

                if (isset($keys[$node['key'] ?? ''])) {
                    $this->problem("{$path}.key", 'key_reused');
                }

                $keys[$node['key'] ?? ''] = true;
                $this->fields($node['inputs'] ?? null, "{$path}.inputs", $credentialTypes);
                $this->outputs($node['outputs'] ?? null, "{$path}.outputs");

                if ($group === 'triggers') {
                    $listensBy = $node['listens_by'] ?? null;

                    if (! in_array($listensBy, ['poll', 'webhook'], true)) {
                        $this->problem("{$path}.listens_by", 'listens_by');
                    } elseif ($listensBy === 'poll' && (! is_int($node['poll_every'] ?? null) || $node['poll_every'] < 60)) {
                        $this->problem("{$path}.poll_every", 'poll_every');
                    }
                }
            }
        }

        if ($keys === []) {
            $this->problems[] = __('plugins.errors.no_nodes');
        }

        return $this->problems;
    }

    /**
     * @param  list<mixed>  $allowed
     * @param  list<mixed>  $hosts  the hosts the plugin asks to reach
     */
    protected function credential(mixed $credential, string $path, array $allowed, array $hosts): ?string
    {
        if (! is_array($credential)) {
            $this->problem($path, 'must_be_object');

            return null;
        }

        $this->string($credential, 'key', PluginManifest::patterns()['key'], 100, $path);
        $this->string($credential, 'label', null, 255, $path);
        $key = is_string($credential['key'] ?? null) ? $credential['key'] : null;

        if ($key !== null && ! in_array($key, $allowed, true)) {
            $this->problem("{$path}.key", 'needs_permission');
        }

        $oauth = ($credential['kind'] ?? null) === 'oauth2';

        if ($oauth) {
            $this->oauth($credential, $path, $hosts);
        } elseif (($credential['kind'] ?? null) !== 'fields') {
            $this->problem("{$path}.kind", 'kind');
        }

        $names = [];

        foreach ((array) ($credential['fields'] ?? []) as $index => $field) {
            if (! is_array($field) || ! is_string($field['name'] ?? null) || ! preg_match('/^[a-z][a-z0-9_]*$/', $field['name']) || ! is_string($field['label'] ?? null)) {
                $this->problem("{$path}.fields.{$index}", 'credential_field');

                continue;
            }

            $names[] = $field['name'];
        }

        $authentication = $credential['authenticate'] ?? null;
        $type = is_array($authentication) ? ($authentication['type'] ?? null) : null;

        // An OAuth connection's authentication may use its tokens too.
        if ($oauth) {
            $names = [...$names, 'access_token'];
        }

        if ($type === 'scheme') {
            if (! in_array($authentication['name'] ?? null, PluginManifest::signingSchemes(), true)) {
                $this->problems[] = __('plugins.errors.unknown_scheme', ['scheme' => (string) ($authentication['name'] ?? '')]);
            }
        } elseif (! in_array($type, PluginManifest::AUTHENTICATIONS, true)) {
            $this->problem("{$path}.authenticate.type", 'one_of', ['values' => implode(', ', [...PluginManifest::AUTHENTICATIONS, 'scheme'])]);
        } else {
            foreach (['name', 'value', 'username', 'password'] as $part) {
                preg_match_all('/\{\{\s*([a-z0-9_]+)\s*\}\}/i', (string) ($authentication[$part] ?? ''), $matches);

                foreach ($matches[1] as $used) {
                    if (! in_array($used, $names, true)) {
                        $this->problem("{$path}.authenticate.{$part}", 'unknown_placeholder', ['field' => $used]);
                    }
                }
            }
        }

        return $key;
    }

    /**
     * An OAuth 2.0 credential's provider: https URLs for its consent page
     * and tokens, on hosts in permissions.hosts, since the token request
     * carries the OAuth app's client secret; and its scopes and consent
     * parameters as text. A host filled in from the connection's fields is
     * checked when the URL is used.
     *
     * @param  array<string, mixed>  $credential
     * @param  list<mixed>  $hosts
     */
    protected function oauth(array $credential, string $path, array $hosts): void
    {
        foreach (['authorize_url', 'token_url'] as $url) {
            $value = $credential[$url] ?? null;

            if (! is_string($value) || ! str_starts_with($value, 'https://')) {
                $this->problem("{$path}.{$url}", 'https_url');

                continue;
            }

            $host = (string) parse_url($value, PHP_URL_HOST);

            if (! str_contains($host, '{{') && ! PluginHttp::hostAllowed(array_values(array_filter($hosts, 'is_string')), $host)) {
                $this->problem("{$path}.{$url}", 'oauth_host_not_permitted', ['host' => $host]);
            }
        }

        $scopes = $credential['scopes'] ?? [];

        if (! is_array($scopes) || ! array_is_list($scopes) || array_filter($scopes, fn (mixed $scope) => ! is_string($scope)) !== []) {
            $this->problem("{$path}.scopes", 'must_be_list');
        }

        $parameters = $credential['authorize_parameters'] ?? [];

        if (! is_array($parameters) || array_filter($parameters, fn (mixed $value, mixed $name) => ! is_string($name) || ! is_string($value), ARRAY_FILTER_USE_BOTH) !== []) {
            $this->problem("{$path}.authorize_parameters", 'string_map');
        }
    }

    /**
     * @param  list<mixed>  $credentialTypes
     */
    protected function fields(mixed $fields, string $path, array $credentialTypes): void
    {
        if (! is_array($fields) || ! array_is_list($fields)) {
            $this->problem($path, 'must_be_list');

            return;
        }

        $names = [];

        foreach ($fields as $index => $field) {
            $at = "{$path}.{$index}";

            if (! is_array($field)) {
                $this->problem($at, 'must_be_object');

                continue;
            }

            $this->string($field, 'name', '/^[a-z_][a-z0-9_]*$/i', 100, $at);
            $this->string($field, 'label', null, 255, $at);

            if (! in_array($field['type'] ?? null, PluginManifest::FIELD_TYPES, true)) {
                $this->problem("{$at}.type", 'one_of', ['values' => implode(', ', PluginManifest::FIELD_TYPES)]);
            }

            if (isset($names[$field['name'] ?? ''])) {
                $this->problem("{$at}.name", 'name_reused');
            }

            $names[$field['name'] ?? ''] = true;

            foreach ((array) ($field['credential_types'] ?? []) as $type) {
                if (! in_array($type, $credentialTypes, true)) {
                    $this->problem("{$at}.credential_types", 'credential_type_not_permitted', ['type' => (string) json_encode($type)]);
                }
            }

            if (($field['type'] ?? null) === 'list') {
                $this->fields($field['fields'] ?? [], "{$at}.fields", $credentialTypes);
            }
        }
    }

    protected function outputs(mixed $outputs, string $path): void
    {
        if (! is_array($outputs) || ! array_is_list($outputs)) {
            $this->problem($path, 'must_be_list');

            return;
        }

        foreach ($outputs as $index => $output) {
            $at = "{$path}.{$index}";

            if (! is_array($output)) {
                $this->problem($at, 'must_be_object');

                continue;
            }

            $this->string($output, 'name', null, 100, $at);
            $this->string($output, 'label', null, 255, $at);

            if (! in_array($output['type'] ?? null, PluginManifest::OUTPUT_TYPES, true)) {
                $this->problem("{$at}.type", 'one_of', ['values' => implode(', ', PluginManifest::OUTPUT_TYPES)]);
            }

            $this->outputs($output['children'] ?? [], "{$at}.children");
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<mixed>
     */
    protected function list(array $data, string $key): array
    {
        $value = $data[$key] ?? [];

        if (! is_array($value) || ! array_is_list($value)) {
            $this->problem($key, 'must_be_list');

            return [];
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function string(array $data, string $key, ?string $pattern, int $max, string $path = ''): void
    {
        $value = $data[$key] ?? null;
        $at = ltrim("{$path}.{$key}", '.');

        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > $max || ($pattern !== null && ! preg_match($pattern, $value))) {
            $this->problem($at, $pattern === null ? 'text' : 'format', ['max' => $max]);
        }
    }

    /**
     * @param  array<string, mixed>  $replace
     */
    protected function problem(string $path, string $problem, array $replace = []): void
    {
        $this->problems[] = __('plugins.manifest.problem', ['path' => $path, 'problem' => __("plugins.manifest.{$problem}", $replace)]);
    }
}
