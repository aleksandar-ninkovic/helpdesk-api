<?php

namespace Tests\Feature\Conversations;

use App\Enums\ConversationStatus;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\SnoozeEndedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * The scheduled task that makes a snooze mean anything.
 *
 * The command runs with no tenant resolved, which is the state TenantScope
 * deliberately does not filter in. That inversion is what lets it ask "who is
 * due anywhere", and it is also what would let it act on the wrong tenant's
 * rows if the second query were not scoped. Both halves are tested here.
 */
class WakeSnoozedConversationsTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    /**
     * A conversation snoozed to a given time, with the agent who snoozed it.
     *
     * @return array{User, Conversation}
     */
    private function snoozed(Tenant $tenant, Carbon $until): array
    {
        return $this->asTenant($tenant, function () use ($until) {
            $agent = User::factory()->create();
            $inbox = Inbox::factory()->create();
            $agent->inboxes()->sync([$inbox->id]);

            $conversation = Conversation::create([
                'inbox_id' => $inbox->id,
                'contact_id' => Contact::factory()->create()->id,
                'subject' => 'Later',
                'status' => ConversationStatus::Open,
            ]);

            // forceFill rather than the action, so a test of the waking side
            // does not depend on the snoozing side being correct.
            $conversation->forceFill([
                'status' => ConversationStatus::Snoozed,
                'snoozed_until' => $until,
                'snoozed_by_id' => $agent->id,
            ])->save();

            return [$agent, $conversation];
        });
    }

    public function test_a_conversation_whose_time_has_come_goes_back_in_the_queue(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        [$agent, $conversation] = $this->snoozed($acme, Carbon::now()->subMinute());

        $this->artisan('conversations:wake')->assertSuccessful();

        $conversation->refresh();

        $this->assertSame(ConversationStatus::Open, $conversation->status);
        $this->assertNull($conversation->snoozed_until);
        $this->assertNull($conversation->snoozed_by_id);

        Notification::assertSentTo($agent, SnoozeEndedNotification::class);
    }

    public function test_a_conversation_that_is_not_due_yet_is_left_alone(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        [, $conversation] = $this->snoozed($acme, Carbon::now()->addHour());

        $this->artisan('conversations:wake')->assertSuccessful();

        $this->assertSame(ConversationStatus::Snoozed, $conversation->fresh()->status);
        Notification::assertNothingSent();
    }

    public function test_every_tenant_is_woken_in_its_own_context(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        [$acmeAgent, $acmeConversation] = $this->snoozed($acme, Carbon::now()->subMinute());
        [$globexAgent, $globexConversation] = $this->snoozed($globex, Carbon::now()->subMinute());

        $this->artisan('conversations:wake')->assertSuccessful();

        // Both woken: the outer query is unscoped on purpose, so one tenant
        // having nothing due must not stop another being processed.
        $this->assertSame(ConversationStatus::Open, $acmeConversation->fresh()->status);
        $this->assertSame(ConversationStatus::Open, $globexConversation->fresh()->status);

        // And each told their own. A notification crossing tenants here would
        // be the context not being set per tenant, which is the failure this
        // command is shaped to avoid.
        Notification::assertSentTo($acmeAgent, SnoozeEndedNotification::class);
        Notification::assertSentTo($globexAgent, SnoozeEndedNotification::class);
        Notification::assertSentToTimes($acmeAgent, SnoozeEndedNotification::class, 1);
    }

    public function test_the_reminder_links_to_the_tenant_that_owns_it(): void
    {
        $globex = Tenant::factory()->create(['slug' => 'globex']);
        [$agent] = $this->snoozed($globex, Carbon::now()->subMinute());

        $this->artisan('conversations:wake')->assertSuccessful();

        // The slug is read from the resolved context rather than passed in, so
        // this is the assertion that catches the context being wrong or stale.
        Notification::assertSentTo(
            $agent,
            SnoozeEndedNotification::class,
            fn (SnoozeEndedNotification $notification) => $notification->tenantSlug === 'globex',
        );
    }

    public function test_a_deactivated_person_is_not_reminded(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        [$agent, $conversation] = $this->snoozed($acme, Carbon::now()->subMinute());

        $this->asTenant($acme, fn () => $agent->update(['deactivated_at' => now()]));

        $this->artisan('conversations:wake')->assertSuccessful();

        // The conversation still wakes: it belongs to the queue, not to them.
        $this->assertSame(ConversationStatus::Open, $conversation->fresh()->status);

        // But nobody is mailed about it, because they cannot act on it.
        Notification::assertNothingSent();
    }

    public function test_running_it_twice_wakes_nothing_a_second_time(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        [$agent] = $this->snoozed($acme, Carbon::now()->subMinute());

        $this->artisan('conversations:wake')->assertSuccessful();
        $this->artisan('conversations:wake')->assertSuccessful();

        // Waking clears the columns that made it due, so the task is safe to
        // run at any time and any number of times. Overlapping scheduler
        // containers during a restart must not double-notify.
        Notification::assertSentToTimes($agent, SnoozeEndedNotification::class, 1);
    }

    public function test_nothing_due_anywhere_is_not_an_error(): void
    {
        Tenant::factory()->create(['slug' => 'acme']);

        $this->artisan('conversations:wake')->assertSuccessful();

        Notification::assertNothingSent();
    }
}
