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
}
