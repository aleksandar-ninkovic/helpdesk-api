<?php

namespace Tests\Feature\Auth;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Every case here runs against a tenant's own subdomain, because that's the
 * only place tenant staff may authenticate — the central domain is platform
 * staff only, covered in CentralDomainAccessTest.
 */
class AuthenticationTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['slug' => 'acme']);
    }

    private function user(array $attributes = []): User
    {
        return $this->asTenant($this->tenant, fn () => User::factory()->create($attributes));
    }

    private function login(array $credentials): TestResponse
    {
        return $this->fromTenantFrontend($this->tenant)
            ->postJson($this->urlFor($this->tenant, '/api/login'), $credentials);
    }

    public function test_users_can_authenticate_with_correct_credentials(): void
    {
        $user = $this->user(['password' => Hash::make('password123')]);

        $this->login(['email' => $user->email, 'password' => 'password123'])
            ->assertNoContent();

        $this->assertAuthenticatedAs($user);
    }

    public function test_users_cannot_authenticate_with_invalid_password(): void
    {
        $user = $this->user(['password' => Hash::make('password123')]);

        $this->login(['email' => $user->email, 'password' => 'wrong-password'])
            ->assertStatus(422);

        $this->assertGuest();
    }

    public function test_login_is_rate_limited_after_too_many_attempts(): void
    {
        $user = $this->user(['password' => Hash::make('password123')]);

        for ($i = 0; $i < 5; $i++) {
            $this->login(['email' => $user->email, 'password' => 'wrong-password']);
        }

        $this->login(['email' => $user->email, 'password' => 'password123'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        $this->assertGuest();

        RateLimiter::clear(strtolower($user->email).'|127.0.0.1');
    }

    public function test_authenticated_user_can_fetch_their_profile(): void
    {
        $user = $this->user();

        $this->actingAs($user)
            ->getJson($this->urlFor($this->tenant, '/api/user'))
            ->assertOk()
            ->assertJsonFragment(['email' => $user->email]);
    }

    public function test_guests_cannot_fetch_a_profile(): void
    {
        $this->getJson($this->urlFor($this->tenant, '/api/user'))
            ->assertUnauthorized();
    }

    public function test_users_can_logout(): void
    {
        $user = $this->user();

        $this->fromTenantFrontend($this->tenant)
            ->actingAs($user)
            ->postJson($this->urlFor($this->tenant, '/api/logout'))
            ->assertNoContent();

        // Not assertGuest(): the auth:sanctum middleware calls
        // Auth::shouldUse('sanctum') while authenticating the request, so
        // the *default* guard checked by a bare assertGuest() ends up being
        // Sanctum's RequestGuard, whose resolved-user cache doesn't get
        // cleared by logging out the underlying 'web' guard. Assert against
        // 'web' directly, the guard the controller actually logs out.
        $this->assertGuest('web');
    }
}
