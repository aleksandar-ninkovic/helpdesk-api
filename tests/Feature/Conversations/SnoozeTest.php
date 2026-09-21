<?php

namespace Tests\Feature\Conversations;

use App\Enums\ConversationStatus;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Putting a conversation down until a time, and the guards around it.
 *
 * The case that matters most is the one that cannot be seen: a conversation
 * left Snoozed with no wake time leaves the queue and never comes back, since
 * the scheduler only ever looks at rows that are due. Several tests here exist
 * only to keep that state unreachable.
 */
class SnoozeTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private Tenant $acme;

    private User $agent;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->acme = Tenant::factory()->create(['slug' => 'acme', 'timezone' => 'Europe/Belgrade']);

        [$this->agent, $this->conversation] = $this->asTenant($this->acme, function () {
            $agent = User::factory()->create();
            $inbox = Inbox::factory()->create();
            $agent->inboxes()->sync([$inbox->id]);

            return [$agent, Conversation::create([
                'inbox_id' => $inbox->id,
                'contact_id' => Contact::factory()->create()->id,
                'subject' => 'Broken widget',
                'status' => ConversationStatus::Open,
            ])];
        });
    }

    private function url(string $path = ''): string
    {
        return $this->urlFor($this->acme, "/api/conversations/{$this->conversation->id}{$path}");
    }

    public function test_an_agent_can_snooze_until_an_explicit_time(): void
    {
        $until = Carbon::now()->addDays(3)->startOfMinute();

        $this->actingAs($this->agent)
            ->postJson($this->url('/snooze'), ['until' => $until->toIso8601String()])
            ->assertOk()
            ->assertJsonPath('data.status', 'snoozed');

        $this->conversation->refresh();

        $this->assertSame(ConversationStatus::Snoozed, $this->conversation->status);
        $this->assertTrue($until->equalTo($this->conversation->snoozed_until));
        // The person to tell, kept apart from the assignee: snoozing does not
        // claim a conversation.
        $this->assertSame($this->agent->id, $this->conversation->snoozed_by_id);
    }

    public function test_a_preset_is_resolved_against_the_tenants_own_clock(): void
    {
        $this->actingAs($this->agent)
            ->postJson($this->url('/snooze'), ['preset' => 'later_today'])
            ->assertOk();

        $this->conversation->refresh();

        // Three hours, expressed in the tenant's timezone and stored in UTC.
        // Asserted as a range rather than an instant so the test does not
        // depend on the second it runs in.
        $this->assertTrue($this->conversation->snoozed_until->between(
            Carbon::now()->addHours(2)->addMinutes(55),
            Carbon::now()->addHours(3)->addMinutes(5),
        ));
    }

    public function test_a_time_that_has_already_passed_is_refused(): void
    {
        $this->actingAs($this->agent)
            ->postJson($this->url('/snooze'), ['until' => Carbon::now()->subHour()->toIso8601String()])
            ->assertStatus(422);

        $this->assertSame(ConversationStatus::Open, $this->conversation->fresh()->status);
    }

    public function test_a_preset_and_an_explicit_time_together_are_refused(): void
    {
        // Two answers to one question. Accepting it would mean picking one
        // silently, and the caller would not know which.
        $this->actingAs($this->agent)
            ->postJson($this->url('/snooze'), [
                'preset' => 'tomorrow',
                'until' => Carbon::now()->addDay()->toIso8601String(),
            ])
            ->assertStatus(422);
    }

    public function test_snoozing_with_neither_is_refused(): void
    {
        $this->actingAs($this->agent)
            ->postJson($this->url('/snooze'), [])
            ->assertStatus(422);
    }

    public function test_a_closed_conversation_cannot_be_snoozed(): void
    {
        $this->conversation->update(['status' => ConversationStatus::Closed]);

        // Closed means finished. Scheduling it to reappear is the opposite of
        // what somebody asked for when they closed it.
        $this->actingAs($this->agent)
            ->postJson($this->url('/snooze'), ['preset' => 'tomorrow'])
            ->assertStatus(422);

        $this->assertSame(ConversationStatus::Closed, $this->conversation->fresh()->status);
    }

    public function test_the_snoozed_status_cannot_be_set_through_a_plain_update(): void
    {
        // The trap this whole design exists to avoid. PATCH sets a status and
        // nothing else, so a conversation Snoozed this way would have a null
        // snoozed_until, never be due, and never come back.
        $this->actingAs($this->agent)
            ->patchJson($this->url(), ['status' => 'snoozed'])
            ->assertStatus(422);

        $this->assertSame(ConversationStatus::Open, $this->conversation->fresh()->status);
    }

    public function test_waking_by_hand_returns_it_to_the_queue(): void
    {
        $this->actingAs($this->agent)
            ->postJson($this->url('/snooze'), ['preset' => 'next_week'])
            ->assertOk();

        $this->actingAs($this->agent)
            ->deleteJson($this->url('/snooze'))
            ->assertOk()
            ->assertJsonPath('data.status', 'open');

        $this->conversation->refresh();

        // Both columns cleared, not just the status: a stale wake time on an
        // open conversation is what makes the scheduler's query wrong later.
        $this->assertNull($this->conversation->snoozed_until);
        $this->assertNull($this->conversation->snoozed_by_id);

        // Nobody is told. The person who asked is looking at it.
        Notification::assertNothingSent();
    }

    public function test_a_snoozed_conversation_leaves_the_default_list(): void
    {
        $this->actingAs($this->agent)
            ->postJson($this->url('/snooze'), ['preset' => 'tomorrow'])
            ->assertOk();

        $this->actingAs($this->agent)
            ->getJson($this->urlFor($this->acme, '/api/conversations'))
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // Still reachable by asking for it, which is how someone reviews what
        // they have put down.
        $this->actingAs($this->agent)
            ->getJson($this->urlFor($this->acme, '/api/conversations?status=snoozed'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->conversation->id);
    }

    public function test_someone_without_access_to_the_inbox_cannot_snooze(): void
    {
        $outsider = $this->asTenant($this->acme, fn () => User::factory()->create());

        // Not a member of the inbox, so not able to touch its conversations.
        $this->actingAs($outsider)
            ->postJson($this->url('/snooze'), ['preset' => 'tomorrow'])
            ->assertForbidden();

        $this->assertSame(ConversationStatus::Open, $this->conversation->fresh()->status);
    }

    public function test_another_tenant_cannot_snooze_this_conversation(): void
    {
        $globex = Tenant::factory()->create(['slug' => 'globex']);
        $stranger = $this->asTenant($globex, fn () => User::factory()->admin()->create());

        $this->actingAs($stranger)
            ->postJson($this->urlFor($globex, "/api/conversations/{$this->conversation->id}/snooze"), [
                'preset' => 'tomorrow',
            ])
            ->assertNotFound();

        $this->assertSame(ConversationStatus::Open, $this->conversation->fresh()->status);
    }
}
