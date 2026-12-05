<?php

namespace Database\Factories;

use App\Models\Plugin;
use App\Models\PluginVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A version whose manifest offers one action and asks for no permissions.
 * Its files are not written; install a real plugin to run one.
 *
 * @extends Factory<PluginVersion>
 */
class PluginVersionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'plugin_id' => Plugin::factory(),
            'version' => '1.0.0',
            'manifest' => fn (array $attributes) => [
                'manifest' => 1,
                'name' => Plugin::query()->whereKey($attributes['plugin_id'])->value('name') ?? '@acme/wag-nodes',
                'version' => $attributes['version'],
                'label' => 'Acme',
                'description' => '',
                'sdk' => '1',
                'main' => 'dist/index.mjs',
                'permissions' => ['hosts' => [], 'credential_types' => []],
                'credentials' => [],
                'nodes' => [['key' => 'ping', 'label' => 'Ping', 'description' => '', 'icon' => 'bolt', 'category' => null, 'inputs' => [], 'outputs' => [], 'timeout' => null]],
                'triggers' => [],
            ],
            'path' => fn (array $attributes) => 'test/'.$attributes['plugin_id'].'/'.$attributes['version'],
            'sha256' => hash('sha256', fake()->uuid()),
            'approved_permissions' => ['hosts' => [], 'credential_types' => []],
        ];
    }
}
