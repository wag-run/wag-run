<?php

namespace Database\Factories;

use App\Enums\DelegatedAccessMethod;
use App\Models\DelegatedAccess;
use App\Models\OidcProvider;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DelegatedAccess>
 */
class DelegatedAccessFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'oidc_provider_id' => OidcProvider::factory(),
            'name' => fake()->unique()->words(2, true),
            'description' => null,
            'method' => DelegatedAccessMethod::RefreshToken,
            'scopes' => 'api://orders/Orders.Read',
            'audience' => null,
            'resource' => null,
            'addresses' => 'https://orders.example.com',
            'workspace_ids' => null,
        ];
    }

    public function tokenExchange(string $audience = 'api://orders'): static
    {
        return $this->state(['method' => DelegatedAccessMethod::TokenExchange, 'audience' => $audience, 'scopes' => 'orders:read']);
    }
}
