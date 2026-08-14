<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    /** @see RegistrationTest::fromFrontend() */
    private function fromFrontend(): static
    {
        $origin = config('cors.allowed_origins.0');

        return $this->withHeaders(['Referer' => $origin.'/']);
    }

    public function test_users_can_authenticate_with_correct_credentials(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('password123'),
        ]);

        $response = $this->fromFrontend()->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'password123',
        ]);

        $response->assertNoContent();
        $this->assertAuthenticatedAs($user);
    }

    public function test_users_cannot_authenticate_with_invalid_password(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('password123'),
        ]);

        $response = $this->fromFrontend()->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $response->assertStatus(422);
        $this->assertGuest();
    }

    public function test_login_is_rate_limited_after_too_many_attempts(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('password123'),
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->fromFrontend()->postJson('/api/login', [
                'email' => $user->email,
                'password' => 'wrong-password',
            ]);
        }

        $response = $this->fromFrontend()->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'password123',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['email']);
        $this->assertGuest();

        RateLimiter::clear(strtolower($user->email).'|127.0.0.1');
    }

    public function test_authenticated_user_can_fetch_their_profile(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->getJson('/api/user');

        $response->assertOk();
        $response->assertJsonFragment(['email' => $user->email]);
    }

    public function test_guests_cannot_fetch_a_profile(): void
    {
        $response = $this->getJson('/api/user');

        $response->assertUnauthorized();
    }

    public function test_users_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->fromFrontend()->actingAs($user)->postJson('/api/logout');

        $response->assertNoContent();

        // Not assertGuest(): the auth:sanctum middleware calls
        // Auth::shouldUse('sanctum') while authenticating the request, so
        // the *default* guard checked by a bare assertGuest() ends up being
        // Sanctum's RequestGuard, whose resolved-user cache doesn't get
        // cleared by logging out the underlying 'web' guard. Assert against
        // 'web' directly, the guard the controller actually logs out.
        $this->assertGuest('web');
    }
}
