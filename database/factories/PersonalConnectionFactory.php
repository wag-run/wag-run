<?php

namespace Database\Factories;

use App\Models\Credential;
use App\Models\PersonalConnection;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PersonalConnection>
 */
class PersonalConnectionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'credential_id' => Credential::factory(),
            'user_id' => User::factory(),
            'config' => [
                'access_token' => fake()->sha256(),
                'refresh_token' => null,
                'expires_at' => null,
                'scopes' => null,
                'account' => null,
            ],
        ];
    }
}
