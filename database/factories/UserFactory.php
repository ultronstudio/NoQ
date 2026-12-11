<?php

namespace Database\Factories;

use App\Enums\OrganizationRole;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Fortify\RecoveryCode;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'is_super_admin' => false,
        ];
    }

    /**
     * Like an installation with a single organization: everybody belongs to it
     * and super admins administer it.
     */
    public function configure(): static
    {
        return $this->afterCreating(fn (User $user) => OrganizationFactory::join(
            OrganizationFactory::default(), $user,
            $user->is_super_admin ? OrganizationRole::Admin : OrganizationRole::Member,
        ));
    }

    public function withoutOrganization(): static
    {
        return $this->newInstance(['afterCreating' => new Collection]);
    }

    public function in(Organization $organization, OrganizationRole $role = OrganizationRole::Member): static
    {
        return $this->withoutOrganization()
            ->afterCreating(fn (User $user) => OrganizationFactory::join($organization, $user, $role));
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * Indicate that the model has two-factor authentication configured.
     */
    public function withTwoFactor(): static
    {
        return $this->state(fn (array $attributes) => [
            'two_factor_secret' => Crypt::encrypt(Str::random(16)),
            'two_factor_recovery_codes' => Crypt::encrypt(json_encode(Collection::times(8, fn () => RecoveryCode::generate())->all())),
            'two_factor_confirmed_at' => now(),
        ]);
    }
}
