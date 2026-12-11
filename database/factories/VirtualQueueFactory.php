<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\VirtualQueue;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VirtualQueue>
 */
class VirtualQueueFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => fn (): int => OrganizationFactory::default()->id,
            'user_id' => User::factory(),
            'name' => fake()->company(),
            'description' => fake()->boolean(70) ? fake()->sentence() : null,
        ];
    }

    /**
     * A queue's creator belongs to its organization.
     */
    public function configure(): static
    {
        return $this->afterCreating(fn (VirtualQueue $queue) => OrganizationFactory::join($queue->organization_id, $queue->user_id));
    }

    public function archived(): static
    {
        return $this->state(fn (array $attributes) => [
            'archived_at' => now(),
        ]);
    }
}
