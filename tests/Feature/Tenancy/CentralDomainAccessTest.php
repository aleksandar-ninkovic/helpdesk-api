<?php

namespace Tests\Feature\Tenancy;

use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * The central domain resolves no tenant, which is deliberate — operator
 * tooling and queued jobs need to read across tenants. These tests pin down
 * that *tenant* users can never reach a request in that state, because two
 * otherwise-correct early returns compose into a cross-tenant leak if they
 * do: TenantScope doesn't filter without a context, and scopeVisibleTo
 * doesn't narrow for a full-access user.
 */
class CentralDomainAccessTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    public function test_a_tenant_admin_session_cannot_read_conversations_on_the_central_domain(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        $this->asTenant($acme, fn () => Conversation::factory()->count(2)->create());
        $this->asTenant($globex, fn () => Conversation::factory()->count(3)->create());

        $acmeAdmin = $this->asTenant($acme, fn () => User::factory()->admin()->create());

        // Without the guard this returns 200 and every tenant's conversations.
        $this->actingAs($acmeAdmin)
            ->getJson('https://laravel12.test/api/conversations')
            ->assertForbidden();
    }

    public function test_a_tenant_user_cannot_authenticate_on_the_central_domain(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);

        $admin = $this->asTenant($acme, fn () => User::factory()->admin()->create());

        $this->withHeaders(['Referer' => 'https://laravel12.test/'])
            ->postJson('https://laravel12.test/api/login', [
                'email' => $admin->email,
                'password' => 'password',
            ])
            ->assertStatus(422);

        $this->assertGuest('web');
    }
}
