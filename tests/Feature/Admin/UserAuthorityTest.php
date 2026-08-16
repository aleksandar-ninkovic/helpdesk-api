<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * The one rule: you may act on someone who ranks below you, never on the
 * owner, never on yourself.
 *
 * Covered exhaustively rather than by example, because this is the part where
 * being wrong means privilege escalation. Each case below is a way the rule
 * could be got wrong while still looking right in the happy path.
 */
class UserAuthorityTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['slug' => 'acme']);
    }

    private function user(string $state = 'create'): User
    {
        return $this->asTenant($this->tenant, fn () => match ($state) {
            'owner' => User::factory()->owner()->create(),
            'admin' => User::factory()->admin()->create(),
            default => User::factory()->create(),
        });
    }

    private function setRole(User $actor, User $target, UserRole $role)
    {
        return $this->actingAs($actor)->patchJson(
            $this->urlFor($this->tenant, "/api/users/{$target->id}"),
            ['role' => $role->value],
        );
    }

    public function test_an_owner_can_promote_an_agent_to_admin(): void
    {
        $target = $this->user();

        $this->setRole($this->user('owner'), $target, UserRole::Admin)->assertOk();

        $this->assertSame(UserRole::Admin, $target->fresh()->role);
    }

    public function test_an_admin_cannot_promote_anyone_to_admin(): void
    {
        $target = $this->user();

        // The target does rank below them, so the rule has to also check the
        // role being handed out — otherwise an admin grants authority they
        // don't have themselves, which is escalation by a longer route.
        $this->setRole($this->user('admin'), $target, UserRole::Admin)->assertForbidden();

        $this->assertSame(UserRole::Agent, $target->fresh()->role);
    }

    public function test_an_admin_cannot_act_on_another_admin(): void
    {
        $this->setRole($this->user('admin'), $this->user('admin'), UserRole::Agent)
            ->assertForbidden();
    }

    public function test_nobody_can_change_the_owners_role(): void
    {
        $owner = $this->user('owner');

        $this->setRole($this->user('admin'), $owner, UserRole::Agent)->assertForbidden();
        $this->assertSame(UserRole::Owner, $owner->fresh()->role);
    }

    public function test_the_owner_cannot_demote_themselves(): void
    {
        $owner = $this->user('owner');

        // Otherwise a tenant can be left with nobody able to promote anyone.
        $this->setRole($owner, $owner, UserRole::Agent)->assertForbidden();
    }

    public function test_an_agent_cannot_change_roles_at_all(): void
    {
        $this->setRole($this->user(), $this->user(), UserRole::Admin)->assertForbidden();
    }

    public function test_owner_cannot_be_assigned_by_invitation_or_update(): void
    {
        $target = $this->user();

        // Owner isn't in the assignable set at all; a tenant has exactly one,
        // and moving it is a transfer rather than a role change.
        $this->setRole($this->user('owner'), $target, UserRole::Owner)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['role']);
    }

    public function test_an_admin_can_deactivate_an_agent_but_not_a_peer(): void
    {
        $admin = $this->user('admin');
        $agent = $this->user();
        $peer = $this->user('admin');

        $this->actingAs($admin)
            ->postJson($this->urlFor($this->tenant, "/api/users/{$agent->id}/deactivate"))
            ->assertOk();

        $this->actingAs($admin)
            ->postJson($this->urlFor($this->tenant, "/api/users/{$peer->id}/deactivate"))
            ->assertForbidden();

        $this->assertNotNull($agent->fresh()->deactivated_at);
        $this->assertNull($peer->fresh()->deactivated_at);
    }

    public function test_nobody_can_deactivate_themselves(): void
    {
        $owner = $this->user('owner');

        // Otherwise the last person able to undo it is the one who can't.
        $this->actingAs($owner)
            ->postJson($this->urlFor($this->tenant, "/api/users/{$owner->id}/deactivate"))
            ->assertForbidden();
    }

    public function test_the_owner_cannot_be_deactivated(): void
    {
        $owner = $this->user('owner');

        $this->actingAs($this->user('admin'))
            ->postJson($this->urlFor($this->tenant, "/api/users/{$owner->id}/deactivate"))
            ->assertForbidden();
    }

    public function test_a_user_from_another_tenant_is_not_even_visible(): void
    {
        $globex = Tenant::factory()->create(['slug' => 'globex']);
        $stranger = $this->asTenant($globex, fn () => User::factory()->create());

        $this->actingAs($this->user('owner'))
            ->postJson($this->urlFor($this->tenant, "/api/users/{$stranger->id}/deactivate"))
            ->assertNotFound();
    }
}
