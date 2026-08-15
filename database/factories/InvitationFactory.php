<?php

namespace Database\Factories;

use App\Enums\UserRole;
use App\Models\Invitation;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Invitation>
 */
class InvitationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'email' => fake()->unique()->safeEmail(),
            'role' => UserRole::Agent,
            'token_hash' => Invitation::hashToken(Str::random(48)),
            'expires_at' => now()->addDays(Invitation::LIFETIME_DAYS),
            'accepted_at' => null,
        ];
    }

    /** Use a known plaintext token, so a test can present it. */
    public function withToken(string $token): static
    {
        return $this->state(fn () => ['token_hash' => Invitation::hashToken($token)]);
    }

    public function expired(): static
    {
        return $this->state(fn () => ['expires_at' => now()->subDay()]);
    }

    public function accepted(): static
    {
        return $this->state(fn () => ['accepted_at' => now()->subHour()]);
    }

    public function role(UserRole $role): static
    {
        return $this->state(fn () => ['role' => $role]);
    }
}
