<?php

namespace Database\Factories;

use App\Models\RoleAssignment;
use App\Models\ServicePoint;
use App\Models\VirtualQueue;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ServicePoint>
 */
class ServicePointFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'virtual_queue_id' => VirtualQueue::factory(),
            'name' => 'Přepážka '.fake()->unique()->numberBetween(1, 1000),
            'sort_order' => 0,
            'is_active' => true,
        ];
    }

    /**
     * With a worker assigned, i.e. able to receive visitors.
     */
    public function staffed(): static
    {
        return $this->afterCreating(function (ServicePoint $servicePoint): void {
            RoleAssignment::factory()->servicePointWorker()->create([
                'virtual_queue_id' => $servicePoint->virtual_queue_id,
                'service_point_id' => $servicePoint->id,
            ]);
        });
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }
}
