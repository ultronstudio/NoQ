<?php

namespace Database\Factories;

use App\Enums\OrganizationRole;
use App\Enums\OrganizationStatus;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Organization>
 */
class OrganizationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->company();

        return [
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(5)),
        ];
    }

    public function suspended(): static
    {
        return $this->state(fn (array $attributes) => ['status' => OrganizationStatus::Suspended]);
    }

    /**
     * The organization other factories use unless told otherwise, so that a
     * test with one organization needs to say nothing about it.
     */
    public static function default(): Organization
    {
        return Organization::query()->where('slug', 'default')->first()
            ?? Organization::factory()->create(['name' => 'Výchozí organizace', 'slug' => 'default']);
    }

    public static function join(Organization|int $organization, User|int $user, OrganizationRole $role = OrganizationRole::Member): void
    {
        Membership::query()->firstOrCreate(
            ['organization_id' => is_int($organization) ? $organization : $organization->id, 'user_id' => is_int($user) ? $user : $user->id],
            ['role' => $role],
        );
    }
}
