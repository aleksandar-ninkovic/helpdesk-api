<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class LogApiRequestTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    public function test_api_requests_are_logged_with_status_ip_and_guest_user(): void
    {
        Log::shouldReceive('channel')
            ->with('api')
            ->once()
            ->andReturnSelf();

        Log::shouldReceive('info')
            ->once()
            ->withArgs(function (string $message, array $context) {
                return $message === 'GET api/user'
                    && $context['status'] === 401
                    && $context['user'] === null
                    && array_key_exists('ip', $context);
            });

        $this->getJson('/api/user')->assertUnauthorized();
    }

    public function test_api_requests_log_the_authenticated_user(): void
    {
        // Tenant staff only exist inside a tenant, and only reach the API
        // on their own subdomain.
        $tenant = Tenant::factory()->create(['slug' => 'acme']);
        $user = $this->asTenant($tenant, fn () => User::factory()->create());

        Log::shouldReceive('channel')
            ->with('api')
            ->once()
            ->andReturnSelf();

        Log::shouldReceive('info')
            ->once()
            ->withArgs(function (string $message, array $context) use ($user) {
                return $message === 'GET api/user'
                    && $context['status'] === 200
                    && $context['user'] === ['id' => $user->id, 'email' => $user->email];
            });

        $this->actingAs($user)->getJson($this->urlFor($tenant, '/api/user'))->assertOk();
    }
}
