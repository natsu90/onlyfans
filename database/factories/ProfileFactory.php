<?php

namespace Database\Factories;

use App\Models\Profile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Profile>
 */
class ProfileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'username' => fake()->unique()->userName(),
            'onlyfans_id' => fake()->unique()->numberBetween(1, 1_000_000_000),
            'name' => fake()->name(),
            'about' => fake()->sentence(),
            'location' => fake()->city(),
            'is_verified' => true,
            'likes' => fake()->numberBetween(0, 500_000),
            'observed_at' => now(),
            'last_attempted_at' => now(),
            'last_refreshed_at' => now(),
        ];
    }

    /**
     * The incident profile as it was after its last valid refresh, two days ago.
     */
    public function lastValidBeforeIncident(): static
    {
        return $this->state(fn (): array => [
            'username' => 'incident-profile',
            'likes' => 120000,
            'revision' => 10,
            'last_attempted_at' => now()->subDays(2),
            'last_refreshed_at' => now()->subDays(2),
        ]);
    }
}
