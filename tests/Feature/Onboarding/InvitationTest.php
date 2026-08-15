<?php

namespace Tests\Feature\Onboarding;

use App\Enums\UserRole;
use App\Models\Invitation;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\InvitationIssued;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class InvitationTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    public function test_an_admin_can_invite_an_agent(): void
    {
        Notification::fake();

        $tenant = Tenant::factory()->create(['slug' => 'acme']);
        $admin = $this->asTenant($tenant, fn () => User::factory()->admin()->create());

        $this->actingAs($admin)
            ->postJson($this->urlFor($tenant, '/api/invitations'), [
                'email' => 'newcomer@example.com',
                'role' => UserRole::Agent->value,
            ])
            ->assertCreated()
            ->assertJsonPath('data.email', 'newcomer@example.com');

        $this->assertDatabaseHas('invitations', [
            'email' => 'newcomer@example.com',
            'tenant_id' => $tenant->id,
        ]);

        Notification::assertSentOnDemand(InvitationIssued::class);
    }

    public function test_the_stored_token_is_a_hash_not_the_token_itself(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);

        [$invitation, $token] = $this->asTenant(
            $tenant,
            fn () => Invitation::issue('someone@example.com', UserRole::Agent)
        );

        $this->assertNotSame($token, $invitation->token_hash);
        $this->assertSame(Invitation::hashToken($token), $invitation->token_hash);
    }

    public function test_an_agent_cannot_invite(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);
        $agent = $this->asTenant($tenant, fn () => User::factory()->create());

        $this->actingAs($agent)
            ->postJson($this->urlFor($tenant, '/api/invitations'), [
                'email' => 'newcomer@example.com',
                'role' => UserRole::Agent->value,
            ])
            ->assertForbidden();
    }

    public function test_owner_cannot_be_handed_out_by_invitation(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);
        $admin = $this->asTenant($tenant, fn () => User::factory()->admin()->create());

        $this->actingAs($admin)
            ->postJson($this->urlFor($tenant, '/api/invitations'), [
                'email' => 'newcomer@example.com',
                'role' => UserRole::Owner->value,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['role']);
    }

    public function test_an_invitation_can_be_previewed_and_accepted(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme', 'name' => 'Acme']);
        $token = Str::random(48);

        $this->asTenant($tenant, fn () => Invitation::factory()
            ->withToken($token)
            ->create(['email' => 'newcomer@example.com']));

        $this->getJson($this->urlFor($tenant, "/api/invitations/token/{$token}"))
            ->assertOk()
            ->assertJson([
                'email' => 'newcomer@example.com',
                'role' => UserRole::Agent->value,
                'tenant' => 'Acme',
            ]);

        $this->fromTenantFrontend($tenant)
            ->postJson($this->urlFor($tenant, "/api/invitations/token/{$token}/accept"), [
                'name' => 'New Comer',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('users', [
            'email' => 'newcomer@example.com',
            'tenant_id' => $tenant->id,
            'role' => UserRole::Agent->value,
        ]);

        $this->assertNotNull(
            Invitation::acrossAllTenants()->where('email', 'newcomer@example.com')->sole()->accepted_at
        );
    }

    public function test_the_email_comes_from_the_invitation_not_the_request(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);
        $token = Str::random(48);

        $this->asTenant($tenant, fn () => Invitation::factory()
            ->withToken($token)
            ->create(['email' => 'intended@example.com']));

        $this->fromTenantFrontend($tenant)
            ->postJson($this->urlFor($tenant, "/api/invitations/token/{$token}/accept"), [
                'name' => 'New Comer',
                'email' => 'attacker@example.com',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('users', ['email' => 'intended@example.com']);
        $this->assertDatabaseMissing('users', ['email' => 'attacker@example.com']);
    }

    public function test_an_expired_invitation_is_refused(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);
        $token = Str::random(48);

        $this->asTenant($tenant, fn () => Invitation::factory()->withToken($token)->expired()->create());

        $this->getJson($this->urlFor($tenant, "/api/invitations/token/{$token}"))
            ->assertNotFound();
    }

    public function test_an_invitation_cannot_be_accepted_twice(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);
        $token = Str::random(48);

        $this->asTenant($tenant, fn () => Invitation::factory()->withToken($token)->accepted()->create());

        $this->fromTenantFrontend($tenant)
            ->postJson($this->urlFor($tenant, "/api/invitations/token/{$token}/accept"), [
                'name' => 'New Comer',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ])
            ->assertNotFound();
    }

    public function test_a_token_issued_by_one_tenant_is_invisible_on_another(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $globex = Tenant::factory()->create(['slug' => 'globex']);
        $token = Str::random(48);

        $this->asTenant($acme, fn () => Invitation::factory()->withToken($token)->create());

        $this->getJson($this->urlFor($globex, "/api/invitations/token/{$token}"))
            ->assertNotFound();
    }

    public function test_inviting_someone_who_already_has_an_account_is_refused(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);

        [$admin] = $this->asTenant($tenant, fn () => [
            User::factory()->admin()->create(),
            User::factory()->create(['email' => 'taken@example.com']),
        ]);

        $this->actingAs($admin)
            ->postJson($this->urlFor($tenant, '/api/invitations'), [
                'email' => 'taken@example.com',
                'role' => UserRole::Agent->value,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    public function test_pending_invitations_of_another_tenant_are_not_listed(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        $admin = $this->asTenant($acme, fn () => User::factory()->admin()->create());
        $this->asTenant($acme, fn () => Invitation::factory()->create());
        $this->asTenant($globex, fn () => Invitation::factory()->count(3)->create());

        $this->actingAs($admin)
            ->getJson($this->urlFor($acme, '/api/invitations'))
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }
}
