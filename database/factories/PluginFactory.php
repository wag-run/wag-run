<?php

namespace Database\Factories;

use App\Models\Organization;
use App\Models\Plugin;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Plugin>
 */
class PluginFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = '@'.fake()->unique()->slug(1).'/wag-nodes';

        return [
            'organization_id' => Organization::factory(),
            'name' => $name,
            'label' => fake()->company(),
            'source' => 'npm',
            'source_ref' => $name,
        ];
    }
}
