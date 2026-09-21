<?php

namespace Tests\Feature\Conversations;

use App\Actions\AutoAssignConversation;
use App\Enums\AssignmentStrategy;
use App\Enums\ConversationStatus;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Who an unowned conversation goes to, and who it never goes to.
 *
 * The cases worth the most here are the negative ones. Handing work to
 * somebody on leave, or to an admin who has never worked the queue, is not a
 * crash: it is a conversation that sits unread for a day, which is the exact
 * failure automatic assignment is supposed to prevent.
 */
class AutoAssignmentTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private Tenant $acme;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = Tenant::factory()->create(['slug' => 'acme']);
    }

    /**
     * An inbox with the given strategy, staffed by the given people.
     *
     * @param  array<int, User>  $members
     */
    private function inbox(AssignmentStrategy $strategy, array $members = []): Inbox
    {
        return $this->asTenant($this->acme, function () use ($strategy, $members) {
            $inbox = Inbox::factory()->create(['assignment_strategy' => $strategy]);
            $inbox->members()->sync(array_map(fn (User $user) => $user->id, $members));

            return $inbox;
        });
    }

    /** @return array<int, User> */
    private function agents(int $count): array
    {
        return $this->asTenant($this->acme, fn () => array_map(
            fn (int $n) => User::factory()->create(['name' => "Agent {$n}"]),
            range(1, $count),
        ));
    }

    private function conversation(Inbox $inbox): Conversation
    {
        return $this->asTenant($this->acme, fn () => Conversation::create([
            'inbox_id' => $inbox->id,
            'contact_id' => Contact::factory()->create()->id,
            'subject' => 'Help',
            'status' => ConversationStatus::Open,
        ]));
    }

    /** Runs the action the way the inbound job does: inside the tenant. */
    private function assign(Conversation $conversation): ?User
    {
        return $this->asTenant($this->acme, fn () => app(AutoAssignConversation::class)($conversation));
    }

    public function test_a_manual_inbox_assigns_nobody(): void
    {
        $agents = $this->agents(2);
        $inbox = $this->inbox(AssignmentStrategy::Manual, $agents);

        $conversation = $this->conversation($inbox);

        $this->assertNull($this->assign($conversation));
        $this->assertNull($conversation->fresh()->assignee_id);
    }

    public function test_round_robin_moves_on_each_time_and_wraps(): void
    {
        [$first, $second, $third] = $this->agents(3);
        $inbox = $this->inbox(AssignmentStrategy::RoundRobin, [$first, $second, $third]);

        $picked = [];

        // Four conversations across three agents: the fourth is what proves
        // the cursor wraps rather than stopping at the end of the list.
        for ($i = 0; $i < 4; $i++) {
            $picked[] = $this->assign($this->conversation($inbox))?->id;
        }

        $this->assertSame([$first->id, $second->id, $third->id, $first->id], $picked);
    }

    public function test_round_robin_skips_someone_who_has_been_deactivated(): void
    {
        [$first, $second] = $this->agents(2);
        $inbox = $this->inbox(AssignmentStrategy::RoundRobin, [$first, $second]);

        $second->update(['deactivated_at' => now()]);

        $this->assertSame($first->id, $this->assign($this->conversation($inbox))?->id);
        $this->assertSame($first->id, $this->assign($this->conversation($inbox))?->id);
    }

    public function test_round_robin_skips_someone_who_is_not_taking_assignments(): void
    {
        [$first, $second] = $this->agents(2);
        $inbox = $this->inbox(AssignmentStrategy::RoundRobin, [$first, $second]);

        $first->update(['accepts_assignments' => false]);

        $this->assertSame($second->id, $this->assign($this->conversation($inbox))?->id);
        $this->assertSame($second->id, $this->assign($this->conversation($inbox))?->id);
    }

    public function test_an_admin_who_is_not_a_member_is_never_picked(): void
    {
        // Admins reach every inbox through the policy without being members.
        // Being able to open a queue is not the same as working it.
        $admin = $this->asTenant($this->acme, fn () => User::factory()->admin()->create());
        $inbox = $this->inbox(AssignmentStrategy::RoundRobin, []);

        $conversation = $this->conversation($inbox);

        $this->assertNull($this->assign($conversation));
        $this->assertNull($conversation->fresh()->assignee_id);
        $this->assertNotNull($admin->id);
    }

    public function test_an_unstaffed_inbox_leaves_the_conversation_unassigned(): void
    {
        $inbox = $this->inbox(AssignmentStrategy::LeastBusy, []);

        $conversation = $this->conversation($inbox);

        $this->assertNull($this->assign($conversation));
        $this->assertNull($conversation->fresh()->assignee_id);
    }

    public function test_a_conversation_that_already_has_an_owner_is_left_alone(): void
    {
        [$first, $second] = $this->agents(2);
        $inbox = $this->inbox(AssignmentStrategy::RoundRobin, [$first, $second]);

        $conversation = $this->conversation($inbox);
        $conversation->update(['assignee_id' => $second->id]);

        $this->assertNull($this->assign($conversation));
        $this->assertSame($second->id, $conversation->fresh()->assignee_id);
    }

    public function test_the_rotation_survives_the_last_assignee_leaving_the_inbox(): void
    {
        [$first, $second, $third] = $this->agents(3);
        $inbox = $this->inbox(AssignmentStrategy::RoundRobin, [$first, $second, $third]);

        $this->assign($this->conversation($inbox));
        $this->assign($this->conversation($inbox));

        // The cursor now points at the second agent. Taking them out of the
        // inbox must not restart the rotation or skip the third: the cursor is
        // an id, and "everyone after this id" still answers correctly when
        // that id is no longer in the list.
        $this->asTenant($this->acme, fn () => $inbox->members()->detach($second->id));

        $this->assertSame($third->id, $this->assign($this->conversation($inbox))?->id);
    }

    public function test_least_busy_picks_whoever_holds_the_fewest_open_conversations(): void
    {
        [$busy, $quiet] = $this->agents(2);
        $inbox = $this->inbox(AssignmentStrategy::LeastBusy, [$busy, $quiet]);

        $this->hold($inbox, $busy, ConversationStatus::Open, 3);
        $this->hold($inbox, $quiet, ConversationStatus::Open, 1);

        $this->assertSame($quiet->id, $this->assign($this->conversation($inbox))?->id);
    }

    public function test_least_busy_does_not_count_work_that_is_finished(): void
    {
        [$first, $second] = $this->agents(2);
        $inbox = $this->inbox(AssignmentStrategy::LeastBusy, [$first, $second]);

        // Five conversations each, but only one of the first agent's is still
        // live. Counting history would permanently penalise whoever has been
        // here longest, which is backwards.
        $this->hold($inbox, $first, ConversationStatus::Resolved, 4);
        $this->hold($inbox, $first, ConversationStatus::Open, 1);
        $this->hold($inbox, $second, ConversationStatus::Open, 3);
        $this->hold($inbox, $second, ConversationStatus::Pending, 2);

        $this->assertSame($first->id, $this->assign($this->conversation($inbox))?->id);
    }

    public function test_an_evenly_loaded_team_falls_back_to_taking_turns(): void
    {
        [$first, $second, $third] = $this->agents(3);
        $inbox = $this->inbox(AssignmentStrategy::LeastBusy, [$first, $second, $third]);

        // Everyone holding the same amount, which is the ordinary case and not
        // the exotic one: a quiet morning where every count is zero, or a
        // steady team where every count is five.
        $this->hold($inbox, $first, ConversationStatus::Open, 2);
        $this->hold($inbox, $second, ConversationStatus::Open, 2);
        $this->hold($inbox, $third, ConversationStatus::Open, 2);

        // The first agent took the last one. With every count tied, sorting on
        // load alone leaves the original order untouched and hands this to the
        // lowest id again, and again, all morning: a "balanced" strategy that
        // is less balanced than plain round-robin. The rotation is the
        // tie-break that stops it.
        //
        // forceFill because the cursor is deliberately not fillable: it is
        // internal state, and no request should be able to set it.
        $this->asTenant(
            $this->acme,
            fn () => $inbox->forceFill(['last_assigned_user_id' => $first->id])->save()
        );

        $this->assertSame($second->id, $this->assign($this->conversation($inbox))?->id);
    }

    /** Gives someone conversations to be busy with. */
    private function hold(Inbox $inbox, User $user, ConversationStatus $status, int $count): void
    {
        $this->asTenant($this->acme, function () use ($inbox, $user, $status, $count) {
            $contact = Contact::factory()->create();

            for ($i = 0; $i < $count; $i++) {
                Conversation::create([
                    'inbox_id' => $inbox->id,
                    'contact_id' => $contact->id,
                    'assignee_id' => $user->id,
                    'subject' => 'Existing',
                    'status' => $status,
                ]);
            }
        });
    }
}
