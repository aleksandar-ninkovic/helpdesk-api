<?php

namespace Tests\Feature\Tenancy;

use App\Models\Invitation;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class TenantIsolationTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    public function test_queries_only_return_records_of_the_current_tenant(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        $acmeUser = User::factory()->create(['tenant_id' => $acme->id]);
        User::factory()->create(['tenant_id' => $globex->id]);

        $visible = app(TenantContext::class)->runFor($acme, fn () => User::all());

        $this->assertCount(1, $visible);
        $this->assertSame($acmeUser->id, $visible->first()->id);
    }

    public function test_a_foreign_tenants_record_cannot_be_fetched_by_id(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        $globexUser = User::factory()->create(['tenant_id' => $globex->id]);

        $found = app(TenantContext::class)->runFor(
            $acme,
            fn () => User::find($globexUser->id)
        );

        $this->assertNull($found, 'a tenant must not be able to read another tenant record by guessing its id');
    }

    public function test_the_escape_hatch_can_read_across_tenants(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        User::factory()->create(['tenant_id' => $acme->id]);
        User::factory()->create(['tenant_id' => $globex->id]);

        $all = app(TenantContext::class)->runFor(
            $acme,
            fn () => User::acrossAllTenants()->get()
        );

        $this->assertCount(2, $all);
    }

    public function test_accepting_an_invitation_creates_a_user_in_that_tenant(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);
        $token = Str::random(48);

        $this->asTenant($tenant, fn () => Invitation::factory()
            ->withToken($token)
            ->create(['email' => 'test@example.com']));

        $this->fromTenantFrontend($tenant)
            ->postJson($this->urlFor($tenant, "/api/invitations/token/{$token}/accept"), [
                'name' => 'Test User',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('users', [
            'email' => 'test@example.com',
            'tenant_id' => $tenant->id,
        ]);
    }

    public function test_the_same_email_can_hold_an_account_in_two_different_tenants(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        $acmeToken = Str::random(48);
        $globexToken = Str::random(48);

        $this->asTenant($acme, fn () => Invitation::factory()
            ->withToken($acmeToken)->create(['email' => 'shared@example.com']));
        $this->asTenant($globex, fn () => Invitation::factory()
            ->withToken($globexToken)->create(['email' => 'shared@example.com']));

        $payload = [
            'name' => 'Shared Person',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ];

        $this->fromTenantFrontend($acme)
            ->postJson($this->urlFor($acme, "/api/invitations/token/{$acmeToken}/accept"), $payload)
            ->assertCreated();

        // Accepting signs the new user in, and the guard caches that resolved
        // user for the rest of the test process. A browser has no such cache:
        // it sends a cookie and the guard re-resolves from the session on
        // every request. Forgetting the guards reproduces that, and is what
        // makes the second acceptance meaningful.
        Auth::forgetGuards();

        $this->fromTenantFrontend($globex)
            ->postJson($this->urlFor($globex, "/api/invitations/token/{$globexToken}/accept"), $payload)
            ->assertCreated();

        $this->assertSame(2, User::acrossAllTenants()->where('email', 'shared@example.com')->count());
    }

    public function test_a_session_from_another_tenant_resolves_as_a_guest(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        $acmeUser = User::factory()->create([
            'tenant_id' => $acme->id,
            'password' => Hash::make('password123'),
        ]);

        $this->fromTenantFrontend($acme)
            ->postJson($this->urlFor($acme, '/api/login'), [
                'email' => $acmeUser->email,
                'password' => 'password123',
            ])
            ->assertNoContent();

        // Re-resolve from the session the way a fresh HTTP request would.
        Auth::forgetGuards();

        // Even handed a session that names a real, currently-logged-in user,
        // globex can't resolve them: the lookup is tenant-scoped, so the
        // request is simply unauthenticated rather than leaking across.
        $this->getJson($this->urlFor($globex, '/api/user'))
            ->assertUnauthorized();
    }

    public function test_a_user_cannot_log_in_on_another_tenants_subdomain(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        $acmeUser = User::factory()->create([
            'tenant_id' => $acme->id,
            'email' => 'user@example.com',
            'password' => Hash::make('password123'),
        ]);

        $this->fromTenantFrontend($globex)
            ->postJson($this->urlFor($globex, '/api/login'), [
                'email' => $acmeUser->email,
                'password' => 'password123',
            ])
            ->assertStatus(422);

        $this->assertGuest('web');
    }

    public function test_a_session_belonging_to_another_tenant_is_rejected(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        $acmeUser = User::factory()->create(['tenant_id' => $acme->id]);

        // Session cookies are host-scoped, so a browser shouldn't be able to
        // reach this state — which is exactly why it's worth pinning down.
        // An acme identity resolved on globex by any means at all must be
        // refused rather than quietly served.
        $this->actingAs($acmeUser)
            ->getJson($this->urlFor($globex, '/api/user'))
            ->assertForbidden();
    }

    public function test_a_session_is_accepted_on_its_own_tenant(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $acmeUser = User::factory()->create(['tenant_id' => $acme->id]);

        $this->actingAs($acmeUser)
            ->getJson($this->urlFor($acme, '/api/user'))
            ->assertOk()
            ->assertJsonFragment(['email' => $acmeUser->email]);
    }
}
