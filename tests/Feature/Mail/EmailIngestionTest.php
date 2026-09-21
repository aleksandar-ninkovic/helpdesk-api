<?php

namespace Tests\Feature\Mail;

use App\Enums\AssignmentStrategy;
use App\Enums\ConversationStatus;
use App\Jobs\ProcessInboundEmail;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\InboundEmail;
use App\Models\Inbox;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\SnoozeEndedNotification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Driven by real .eml fixtures rather than hand-built arrays, so the parser is
 * exercised on the sort of thing a mail client actually emits: folded headers,
 * quoted replies, MIME structure: instead of on what we imagined it emits.
 */
class EmailIngestionTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private Tenant $acme;

    protected function setUp(): void
    {
        parent::setUp();

        // Notifications fan out from RecordMessage; this suite is about
        // ingestion, so they're silenced rather than asserted here.
        Notification::fake();

        $this->acme = Tenant::factory()->create(['slug' => 'acme']);

        $this->asTenant($this->acme, function () {
            Inbox::factory()->create(['name' => 'Support', 'address' => 'support@acme.test']);
            Inbox::factory()->create(['name' => 'Billing', 'address' => 'billing@acme.test']);
        });
    }

    /** Runs a fixture through the real pipeline, exactly as the endpoint would. */
    private function ingest(string $fixture): InboundEmail
    {
        $raw = file_get_contents(base_path("tests/Fixtures/mail/{$fixture}"));

        preg_match('/^Message-ID:\s*<([^>]+)>/mi', $raw, $matches);

        $inbound = InboundEmail::create([
            'raw' => $raw,
            'message_id' => $matches[1] ?? null,
            'status' => InboundEmail::STATUS_PENDING,
        ]);

        ProcessInboundEmail::dispatchSync($inbound);

        return $inbound->fresh();
    }

    /** @return Collection<int, Conversation> */
    private function conversations()
    {
        return $this->asTenant($this->acme, fn () => Conversation::with('messages')->get());
    }

    public function test_an_inbound_email_arrives_already_assigned_when_the_inbox_asks(): void
    {
        $agent = $this->asTenant($this->acme, function () {
            $agent = User::factory()->create(['name' => 'Ada']);

            $support = Inbox::where('address', 'support@acme.test')->firstOrFail();
            $support->update(['assignment_strategy' => AssignmentStrategy::RoundRobin]);
            $support->members()->sync([$agent->id]);

            return $agent;
        });

        $this->ingest('new-thread.eml');

        // The end-to-end check the unit tests cannot make: that the action is
        // actually on the path an email takes, and runs inside the tenant it
        // was routed to.
        $this->assertSame($agent->id, $this->conversations()->first()->assignee_id);
    }

    public function test_an_inbound_email_stays_unassigned_on_a_manual_inbox(): void
    {
        $this->asTenant($this->acme, function () {
            $agent = User::factory()->create();
            Inbox::where('address', 'support@acme.test')->firstOrFail()
                ->members()->sync([$agent->id]);
        });

        $this->ingest('new-thread.eml');

        // Manual is the default, and staffing an inbox must not quietly turn
        // automatic assignment on.
        $this->assertNull($this->conversations()->first()->assignee_id);
    }

    public function test_a_new_email_creates_a_conversation_contact_and_message(): void
    {
        $inbound = $this->ingest('new-thread.eml');

        $this->assertSame(InboundEmail::STATUS_PROCESSED, $inbound->status);
        $this->assertSame($this->acme->id, $inbound->tenant_id);

        $conversation = $this->conversations()->sole();

        $this->assertSame('Password reset email never arrives', $conversation->subject);
        $this->assertSame(ConversationStatus::Open, $conversation->status);
        $this->assertCount(1, $conversation->messages);
        $this->assertStringContainsString('asked for a reset three times', $conversation->messages->first()->body_text);

        $contact = $this->asTenant($this->acme, fn () => Contact::sole());
        $this->assertSame('ana@example.com', $contact->email);
        $this->assertSame('Ana Petrovic', $contact->name);
    }

    public function test_the_recipient_address_chooses_the_inbox(): void
    {
        $this->ingest('html-only.eml');

        $conversation = $this->conversations()->sole();

        $this->assertSame('Billing', $conversation->inbox->name);
    }

    public function test_html_only_mail_still_produces_readable_text(): void
    {
        $this->ingest('html-only.eml');

        $message = $this->conversations()->sole()->messages->first();

        $this->assertStringContainsString('billed twice', $message->body_text);
        $this->assertStringNotContainsString('<p>', $message->body_text);
        // The original is kept alongside; the text version is a convenience,
        // not a replacement.
        $this->assertStringContainsString('<p>', $message->body_html);
    }

    public function test_a_reply_threads_onto_the_same_conversation(): void
    {
        $this->ingest('new-thread.eml');

        // Stands in for the agent's reply, which is what the fixture's
        // In-Reply-To points at.
        $this->asTenant($this->acme, function () {
            $conversation = Conversation::sole();
            Message::factory()->inConversation($conversation)->create([
                'source_message_id' => 'agent-001@acme.test',
            ]);
        });

        $this->ingest('reply-in-reply-to.eml');

        $conversations = $this->conversations();

        $this->assertCount(1, $conversations, 'the reply must not start a second conversation');
        $this->assertCount(3, $conversations->sole()->messages);
    }

    public function test_a_reply_threads_on_references_when_in_reply_to_is_absent(): void
    {
        $this->ingest('new-thread.eml');
        $this->ingest('reply-references-only.eml');

        $this->assertCount(1, $this->conversations());
    }

    public function test_a_reference_to_another_tenants_message_does_not_cross_over(): void
    {
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        // globex holds the message the incoming reply claims to answer. Nothing
        // about the email says which tenant it belongs to except the recipient,
        // so this is the case where threading could leak across tenants.
        $this->asTenant($globex, function () {
            $conversation = Conversation::factory()->create();
            Message::factory()->inConversation($conversation)->create([
                'source_message_id' => 'ana-001@example.com',
            ]);
        });

        $this->ingest('reply-references-only.eml');

        $this->assertCount(
            1,
            $this->conversations(),
            'it must start a fresh conversation in acme rather than joining globex'
        );

        $this->assertCount(
            1,
            $this->asTenant($globex, fn () => Conversation::with('messages')->get()->first()->messages),
            'globex must be untouched'
        );
    }

    public function test_a_second_email_from_the_same_person_reuses_their_contact(): void
    {
        $this->ingest('new-thread.eml');
        $this->ingest('reply-references-only.eml');

        // Same sender, so the same contact, not a second record with the
        // same address.
        $this->assertCount(1, $this->asTenant($this->acme, fn () => Contact::all()));
    }

    public function test_redelivery_of_the_same_message_changes_nothing(): void
    {
        config(['mail_ingestion.secret' => 'test-secret']);

        $raw = file_get_contents(base_path('tests/Fixtures/mail/new-thread.eml'));

        $post = fn () => $this->call(
            'POST',
            'https://helpdesk.test/api/mail/inbound',
            server: ['HTTP_X_INBOUND_SECRET' => 'test-secret', 'CONTENT_TYPE' => 'message/rfc822'],
            content: $raw,
        );

        $post()->assertStatus(202)->assertJsonPath('status', 'accepted');

        // Providers redeliver as a matter of course, so a second delivery has
        // to be recognised rather than treated as a new message. Answering 202
        // rather than an error is deliberate: it stops the provider retrying.
        $post()->assertStatus(202)->assertJsonPath('status', 'duplicate');

        $this->assertSame(1, InboundEmail::count());
    }

    public function test_the_job_also_dedupes_when_the_header_was_not_seen_on_receipt(): void
    {
        // A provider that posts a format the cheap header scan can't read
        // leaves message_id null, so the unique index can't catch redelivery.
        // The job checks again once it has properly parsed the mail.
        $this->ingest('new-thread.eml');

        $raw = file_get_contents(base_path('tests/Fixtures/mail/new-thread.eml'));
        $second = InboundEmail::create([
            'raw' => $raw,
            'message_id' => null,
            'status' => InboundEmail::STATUS_PENDING,
        ]);

        ProcessInboundEmail::dispatchSync($second);

        $this->assertSame(InboundEmail::STATUS_DUPLICATE, $second->fresh()->status);
        $this->assertCount(1, $this->conversations());
        $this->assertCount(1, $this->conversations()->sole()->messages);
    }

    public function test_mail_to_an_unknown_address_is_recorded_and_not_retried(): void
    {
        $inbound = $this->ingest('unknown-recipient.eml');

        $this->assertSame(InboundEmail::STATUS_UNROUTABLE, $inbound->status);
        $this->assertStringContainsString('nobody@unknown.test', $inbound->error);
        $this->assertCount(0, $this->conversations());
    }

    public function test_a_contacts_reply_wakes_a_snoozed_conversation_early(): void
    {
        $this->ingest('new-thread.eml');

        $agent = $this->asTenant($this->acme, function () {
            $agent = User::factory()->create();

            Conversation::firstOrFail()->forceFill([
                'status' => ConversationStatus::Snoozed,
                'snoozed_until' => now()->addWeek(),
                'snoozed_by_id' => $agent->id,
            ])->save();

            return $agent;
        });

        $this->ingest('reply-in-reply-to.eml');

        $conversation = $this->conversations()->first();

        // The contact answered before the timer did, so the reminder is moot.
        // Both columns clear, not just the status: a stale wake time on an
        // open conversation is what makes the scheduler's query wrong later.
        $this->assertSame(ConversationStatus::Open, $conversation->status);
        $this->assertNull($conversation->snoozed_until);
        $this->assertNull($conversation->snoozed_by_id);

        // And no reminder. The reply raises a notification of its own, and two
        // for one event reads as a bug rather than as thoroughness.
        Notification::assertNotSentTo($agent, SnoozeEndedNotification::class);
    }

    public function test_a_reply_reopens_a_resolved_conversation(): void
    {
        $this->ingest('new-thread.eml');

        $this->asTenant($this->acme, function () {
            Conversation::sole()->update(['status' => ConversationStatus::Resolved]);
        });

        $this->ingest('reply-references-only.eml');

        $this->assertSame(ConversationStatus::Open, $this->conversations()->sole()->status);
    }

    public function test_a_reply_to_a_closed_conversation_starts_a_new_one(): void
    {
        $this->ingest('new-thread.eml');

        $this->asTenant($this->acme, function () {
            Conversation::sole()->update(['status' => ConversationStatus::Closed]);
        });

        $this->ingest('reply-references-only.eml');

        // Closed means finished. An old thread shouldn't come back to life
        // because someone replied to a months-old email.
        $conversations = $this->conversations();
        $this->assertCount(2, $conversations);
        $this->assertSame(ConversationStatus::Closed, $conversations->firstWhere('status', ConversationStatus::Closed)->status);
    }
}
