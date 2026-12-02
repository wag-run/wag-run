<?php

namespace Database\Factories;

use App\Models\ApiImport;
use App\Models\ApiOperation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ApiOperation>
 */
class ApiOperationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'api_import_id' => ApiImport::factory(),
            'key' => 'list_things',
            'method' => 'GET',
            'path' => '/things',
            'label' => 'List things',
            'description' => null,
            'enabled' => true,
            'removed_upstream' => false,
            'inputs' => [],
            'outputs' => [],
            'body' => null,
            'trigger' => ['list_path' => '', 'id_path' => 'id'],
            'trigger_enabled' => false,
        ];
    }
}
