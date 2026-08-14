<?php

namespace Tests\Feature\Conversations;

use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Who may see what, within a single tenant. Cross-tenant access is covered
 * by the isolation tests; here everyone shares a tenant and differs only in
 * role and inbox membership.
 */
class ConversationAccessTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    public function test_an_agent_only_lists_conversations_from_inboxes_they_belong_to(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);

        [$agent, $mine] = $this->asTenant($tenant, function () {
            $support = Inbox::factory()->create(['name' => 'Support']);
            $billing = Inbox::factory()->create(['name' => 'Billing']);

            $agent = User::factory()->create();
            $agent->inboxes()->attach($support);

            $mine = Conversation::factory()->inInbox($support)->create();
            Conversation::factory()->inInbox($billing)->create();

            return [$agent, $mine];
        });

        $response = $this->actingAs($agent)
            ->getJson($this->urlFor($tenant, '/api/conversations'))
            ->assertOk();

        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $mine->id);
    }

    public function test_an_admin_lists_every_conversation_in_the_tenant(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);

        $admin = $this->asTenant($tenant, function () {
            Conversation::factory()->count(3)->create();

            // Deliberately no inbox memberships: an admin's reach must not
            // depend on them.
            return User::factory()->admin()->create();
        });

        $this->actingAs($admin)
            ->getJson($this->urlFor($tenant, '/api/conversations'))
            ->assertOk()
            ->assertJsonCount(3, 'data');
    }

    public function test_an_agent_cannot_read_a_conversation_from_an_inbox_they_lack(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);

        [$agent, $offLimits] = $this->asTenant($tenant, function () {
            $agent = User::factory()->create();
            $agent->inboxes()->attach(Inbox::factory()->create());

            return [$agent, Conversation::factory()->create()];
        });

        $this->actingAs($agent)
            ->getJson($this->urlFor($tenant, "/api/conversations/{$offLimits->id}"))
            ->assertForbidden();
    }

    public function test_an_agent_can_read_a_conversation_in_their_own_inbox(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);

        [$agent, $conversation] = $this->asTenant($tenant, function () {
            $inbox = Inbox::factory()->create();
            $agent = User::factory()->create();
            $agent->inboxes()->attach($inbox);

            return [$agent, Conversation::factory()->inInbox($inbox)->create()];
        });

        $this->actingAs($agent)
            ->getJson($this->urlFor($tenant, "/api/conversations/{$conversation->id}"))
            ->assertOk()
            ->assertJsonPath('data.id', $conversation->id);
    }

    public function test_the_inbox_list_reflects_role_and_membership(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);

        [$agent, $admin] = $this->asTenant($tenant, function () {
            $support = Inbox::factory()->create();
            Inbox::factory()->count(2)->create();

            $agent = User::factory()->create();
            $agent->inboxes()->attach($support);

            return [$agent, User::factory()->admin()->create()];
        });

        $this->actingAs($agent)
            ->getJson($this->urlFor($tenant, '/api/inboxes'))
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->actingAs($admin)
            ->getJson($this->urlFor($tenant, '/api/inboxes'))
            ->assertOk()
            ->assertJsonCount(3, 'data');
    }
}
