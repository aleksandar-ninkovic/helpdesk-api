<?php

namespace Database\Factories;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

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
            'role' => UserRole::Agent,
            'remember_token' => Str::random(10),
        ];
    }

    /** Reaches every inbox in their tenant, without inbox membership. */
    public function admin(): static
    {
        return $this->state(fn () => ['role' => UserRole::Admin]);
    }

    public function owner(): static
    {
        return $this->state(fn () => ['role' => UserRole::Owner]);
    }

    /**
     * Platform staff belong to no tenant, so build these *outside* any
     * TenantContext. Setting tenant_id null here can't prevent the stamp —
     * BelongsToTenant fills exactly when the column is null — so creating one
     * inside a tenant context throws from assertRoleMatchesTenancy, which is
     * the intended signal rather than a snag to work around.
     */
    public function platformAdmin(): static
    {
        return $this->state(fn () => ['role' => UserRole::PlatformAdmin]);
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
}
