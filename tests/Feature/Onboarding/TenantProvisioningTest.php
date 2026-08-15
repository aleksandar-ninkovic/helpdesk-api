<?php

namespace Tests\Feature\Onboarding;

use App\Enums\UserRole;
use App\Models\Invitation;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\InvitationIssued;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class TenantProvisioningTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private function platformAdmin(): User
    {
        return User::factory()->platformAdmin()->create();
    }

    public function test_a_platform_admin_creates_a_tenant_and_invites_its_owner(): void
    {
        Notification::fake();

        $this->actingAs($this->platformAdmin())
            ->postJson('https://laravel12.test/api/tenants', [
                'name' => 'Initech',
                'slug' => 'initech',
                'owner_email' => 'boss@initech.com',
            ])
            ->assertCreated()
            ->assertJsonPath('slug', 'initech')
            ->assertJsonPath('owner_invited', 'boss@initech.com');

        $tenant = Tenant::where('slug', 'initech')->sole();

        // Created on the central domain, where there is no tenant context —
        // this asserts the runFor() wrapping actually stamped it.
        $this->assertDatabaseHas('invitations', [
            'tenant_id' => $tenant->id,
            'email' => 'boss@initech.com',
            'role' => UserRole::Owner->value,
        ]);

        Notification::assertSentOnDemand(InvitationIssued::class);
    }

    public function test_the_owner_accepts_and_becomes_the_tenants_owner(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'initech']);

        [$invitation, $token] = $this->asTenant(
            $tenant,
            fn () => Invitation::issue('boss@initech.com', UserRole::Owner)
        );

        $this->fromTenantFrontend($tenant)
            ->postJson($this->urlFor($tenant, "/api/invitations/token/{$token}/accept"), [
                'name' => 'The Boss',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('users', [
            'email' => 'boss@initech.com',
            'tenant_id' => $tenant->id,
            'role' => UserRole::Owner->value,
        ]);
    }

    public function test_a_tenant_admin_cannot_provision_tenants(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);
        $admin = $this->asTenant($tenant, fn () => User::factory()->admin()->create());

        // Refused before the policy is even reached: a tenant user has no
        // business on the central domain at all.
        $this->actingAs($admin)
            ->postJson('https://laravel12.test/api/tenants', [
                'name' => 'Initech',
                'slug' => 'initech',
                'owner_email' => 'boss@initech.com',
            ])
            ->assertForbidden();
    }

    public function test_a_platform_admin_cannot_authenticate_on_a_tenant_subdomain(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);
        $platform = $this->platformAdmin();

        $this->fromTenantFrontend($tenant)
            ->postJson($this->urlFor($tenant, '/api/login'), [
                'email' => $platform->email,
                'password' => 'password',
            ])
            ->assertStatus(422);

        $this->assertGuest('web');
    }

    public function test_a_platform_admin_signs_in_on_the_central_domain(): void
    {
        $platform = $this->platformAdmin();

        $this->withHeaders(['Referer' => 'https://laravel12.test/'])
            ->postJson('https://laravel12.test/api/login', [
                'email' => $platform->email,
                'password' => 'password',
            ])
            ->assertNoContent();

        $this->assertAuthenticatedAs($platform);
    }

    public function test_a_slug_that_is_not_a_single_dns_label_is_rejected(): void
    {
        $this->actingAs($this->platformAdmin())
            ->postJson('https://laravel12.test/api/tenants', [
                'name' => 'Initech',
                // Would fall outside the one-level wildcard certificate, and
                // ResolveTenant refuses nested subdomains anyway.
                'slug' => 'eu.initech',
                'owner_email' => 'boss@initech.com',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['slug']);
    }

    public function test_a_platform_admin_must_not_belong_to_a_tenant(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);

        $this->expectException(\LogicException::class);

        // BelongsToTenant would stamp a tenant here, which the role forbids.
        $this->asTenant($tenant, fn () => User::factory()->platformAdmin()->create());
    }
}
