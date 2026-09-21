<?php

namespace Tests\Feature\Admin;

use App\Enums\AssignmentStrategy;
use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class InboxManagementTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['slug' => 'acme']);
        $this->admin = $this->asTenant($this->tenant, fn () => User::factory()->admin()->create());
    }

    public function test_an_admin_can_create_an_inbox_and_staff_it(): void
    {
        $agent = $this->asTenant($this->tenant, fn () => User::factory()->create());

        $this->actingAs($this->admin)
            ->postJson($this->urlFor($this->tenant, '/api/inboxes'), [
                'name' => 'Careers',
                'address' => 'careers@acme.test',
                'member_ids' => [$agent->id],
            ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Careers')
            ->assertJsonPath('data.members.0.id', $agent->id);

        $this->assertDatabaseHas('inboxes', [
            'address' => 'careers@acme.test',
            'tenant_id' => $this->tenant->id,
        ]);
    }

    public function test_an_admin_can_change_how_an_inbox_assigns_work(): void
    {
        $inbox = $this->asTenant($this->tenant, fn () => Inbox::factory()->create());

        $this->actingAs($this->admin)
            ->patchJson($this->urlFor($this->tenant, "/api/inboxes/{$inbox->id}"), [
                'assignment_strategy' => 'least_busy',
            ])
            ->assertOk()
            ->assertJsonPath('data.assignment_strategy', 'least_busy');

        $this->assertSame(AssignmentStrategy::LeastBusy, $inbox->fresh()->assignment_strategy);
    }

    public function test_an_inbox_starts_out_assigning_nothing(): void
    {
        $inbox = $this->asTenant($this->tenant, fn () => Inbox::factory()->create());

        // Pinned, because the default is the whole safety argument: adding
        // this feature must not change what any existing inbox does.
        $this->assertSame(AssignmentStrategy::Manual, $inbox->fresh()->assignment_strategy);
    }

    public function test_an_unknown_assignment_strategy_is_refused(): void
    {
        $inbox = $this->asTenant($this->tenant, fn () => Inbox::factory()->create());

        $this->actingAs($this->admin)
            ->patchJson($this->urlFor($this->tenant, "/api/inboxes/{$inbox->id}"), [
                'assignment_strategy' => 'whoever_is_nearest',
            ])
            ->assertStatus(422);
    }

    public function test_an_agent_cannot_change_how_an_inbox_assigns_work(): void
    {
        $agent = $this->asTenant($this->tenant, fn () => User::factory()->create());
        $inbox = $this->asTenant($this->tenant, fn () => Inbox::factory()->create());

        // Who gets handed work is a staffing decision, so it sits behind the
        // same policy as membership rather than being an agent preference.
        $this->actingAs($agent)
            ->patchJson($this->urlFor($this->tenant, "/api/inboxes/{$inbox->id}"), [
                'assignment_strategy' => 'round_robin',
            ])
            ->assertForbidden();

        $this->assertSame(AssignmentStrategy::Manual, $inbox->fresh()->assignment_strategy);
    }

    public function test_an_agent_cannot_create_an_inbox(): void
    {
        $agent = $this->asTenant($this->tenant, fn () => User::factory()->create());

        $this->actingAs($agent)
            ->postJson($this->urlFor($this->tenant, '/api/inboxes'), [
                'name' => 'Careers',
                'address' => 'careers@acme.test',
            ])
            ->assertForbidden();
    }

    public function test_membership_is_replaced_wholesale_when_sent(): void
    {
        [$inbox, $first, $second] = $this->asTenant($this->tenant, function () {
            $inbox = Inbox::factory()->create();
            $first = User::factory()->create();
            $second = User::factory()->create();
            $inbox->members()->attach($first);

            return [$inbox, $first, $second];
        });

        $this->actingAs($this->admin)
            ->patchJson($this->urlFor($this->tenant, "/api/inboxes/{$inbox->id}"), [
                'member_ids' => [$second->id],
            ])
            ->assertOk()
            ->assertJsonCount(1, 'data.members')
            ->assertJsonPath('data.members.0.id', $second->id);

        $this->assertFalse($inbox->members()->whereKey($first->id)->exists());
    }

    public function test_omitting_member_ids_leaves_membership_alone(): void
    {
        [$inbox, $member] = $this->asTenant($this->tenant, function () {
            $inbox = Inbox::factory()->create();
            $member = User::factory()->create();
            $inbox->members()->attach($member);

            return [$inbox, $member];
        });

        // An absent key means "don't touch"; an empty array would mean "nobody".
        $this->actingAs($this->admin)
            ->patchJson($this->urlFor($this->tenant, "/api/inboxes/{$inbox->id}"), ['name' => 'Renamed'])
            ->assertOk();

        $this->assertTrue($inbox->members()->whereKey($member->id)->exists());
        $this->assertSame('Renamed', $inbox->fresh()->name);
    }

    public function test_a_member_from_another_tenant_is_rejected(): void
    {
        $globex = Tenant::factory()->create(['slug' => 'globex']);
        $stranger = $this->asTenant($globex, fn () => User::factory()->create());
        $inbox = $this->asTenant($this->tenant, fn () => Inbox::factory()->create());

        $this->actingAs($this->admin)
            ->patchJson($this->urlFor($this->tenant, "/api/inboxes/{$inbox->id}"), [
                'member_ids' => [$stranger->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['member_ids.0']);
    }

    public function test_an_inbox_holding_conversations_cannot_be_deleted(): void
    {
        $inbox = $this->asTenant($this->tenant, function () {
            $inbox = Inbox::factory()->create();
            Conversation::factory()->inInbox($inbox)->create();

            return $inbox;
        });

        // The foreign key cascades, so allowing this would delete the
        // conversations too: reorganising inboxes must not destroy history.
        $this->actingAs($this->admin)
            ->deleteJson($this->urlFor($this->tenant, "/api/inboxes/{$inbox->id}"))
            ->assertStatus(409);

        $this->assertDatabaseHas('inboxes', ['id' => $inbox->id]);
    }

    public function test_an_empty_inbox_can_be_deleted(): void
    {
        $inbox = $this->asTenant($this->tenant, fn () => Inbox::factory()->create());

        $this->actingAs($this->admin)
            ->deleteJson($this->urlFor($this->tenant, "/api/inboxes/{$inbox->id}"))
            ->assertNoContent();

        $this->assertDatabaseMissing('inboxes', ['id' => $inbox->id]);
    }

    public function test_two_tenants_may_use_the_same_inbox_address(): void
    {
        $globex = Tenant::factory()->create(['slug' => 'globex']);
        $this->asTenant($globex, fn () => Inbox::factory()->create(['address' => 'support@shared.test']));

        // The unique rule builds its own query and so runs outside
        // TenantScope; this asserts the explicit tenant_id constraint on it.
        $this->actingAs($this->admin)
            ->postJson($this->urlFor($this->tenant, '/api/inboxes'), [
                'name' => 'Support',
                'address' => 'support@shared.test',
            ])
            ->assertCreated();
    }
}
