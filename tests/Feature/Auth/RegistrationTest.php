<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Sanctum only starts a session for requests it recognizes as coming
     * from a trusted frontend (see config/sanctum.php `stateful`), which it
     * detects via the Referer/Origin header — so tests need to send one
     * too, just like the real SPA does.
     */
    private function fromFrontend(): static
    {
        $origin = config('cors.allowed_origins.0');

        return $this->withHeaders(['Referer' => $origin.'/']);
    }

    public function test_new_users_can_register(): void
    {
        $response = $this->fromFrontend()->postJson('/api/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertCreated();
        $this->assertTrue(Auth::check());
        $this->assertDatabaseHas('users', ['email' => 'test@example.com']);
    }

    public function test_registration_requires_name_email_and_password(): void
    {
        $response = $this->fromFrontend()->postJson('/api/register', []);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['name', 'email', 'password']);
    }

    public function test_registration_fails_with_duplicate_email(): void
    {
        User::factory()->create(['email' => 'test@example.com']);

        $response = $this->fromFrontend()->postJson('/api/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['email']);
    }

    public function test_registration_requires_matching_password_confirmation(): void
    {
        $response = $this->fromFrontend()->postJson('/api/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password123',
            'password_confirmation' => 'not-the-same',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['password']);
    }
}
