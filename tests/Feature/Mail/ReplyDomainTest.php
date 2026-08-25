<?php

namespace Tests\Feature\Mail;

use App\Jobs\ProcessInboundEmail;
use App\Mail\Ingestion\ReplyAddress;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\InboundEmail;
use App\Models\Inbox;
use App\Models\Message;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Where a reply comes back to, separately from what address mail is sent from.
 *
 * Sending as a tenant's own domain needs their DNS; receiving a reply only
 * needs an address that reaches us. Keeping the two apart means a later change
 * to sending never invalidates reply addresses already in people's mailboxes —
 * which is the expensive half, since those cannot be recalled.
 */
class ReplyDomainTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Mail::fake();
    }

    private function inboxFor(Tenant $tenant, string $address): Inbox
    {
        return $this->asTenant(
            $tenant,
            fn () => Inbox::factory()->create(['name' => 'Support', 'address' => $address])
        );
    }

    private function conversationIn(Tenant $tenant, Inbox $inbox): Conversation
    {
        return $this->asTenant($tenant, function () use ($inbox) {
            $contact = Contact::factory()->create(['email' => 'ana@example.com']);
            $conversation = Conversation::factory()->inInbox($inbox)->from($contact)->create();

            Message::factory()->inConversation($conversation)->fromContact($contact)->create();

            return $conversation;
        });
    }

    private function deliver(string $to, string $messageId): void
    {
        $raw = implode("\r\n", [
            'From: Ana Petrovic <ana@example.com>',
            "To: {$to}",
            'Subject: following up',
            "Message-ID: <{$messageId}>",
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=utf-8',
            '',
            'Replying to whatever address you gave me.',
        ]);

        ProcessInboundEmail::dispatchSync(InboundEmail::create([
            'raw' => $raw,
            'message_id' => $messageId,
            'status' => InboundEmail::STATUS_PENDING,
        ]));
    }

    public function test_without_a_reply_domain_the_address_is_the_inbox_tagged(): void
    {
        config(['mail_ingestion.reply_domain' => null]);

        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $inbox = $this->inboxFor($acme, 'support@acme.test');
        $conversation = $this->conversationIn($acme, $inbox);

        $this->assertSame(
            "support+c{$conversation->id}@acme.test",
            ReplyAddress::for($inbox, $conversation)
        );
    }

    public function test_with_a_reply_domain_the_address_carries_the_inbox_id(): void
    {
        config(['mail_ingestion.reply_domain' => 'reply.example.net']);

        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $inbox = $this->inboxFor($acme, 'support@acme.test');
        $conversation = $this->conversationIn($acme, $inbox);

        $this->assertSame(
            "in{$inbox->id}+c{$conversation->id}@reply.example.net",
            ReplyAddress::for($inbox, $conversation)
        );
    }

    public function test_a_reply_to_the_shared_domain_reaches_its_conversation(): void
    {
        config(['mail_ingestion.reply_domain' => 'reply.example.net']);

        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $inbox = $this->inboxFor($acme, 'support@acme.test');
        $conversation = $this->conversationIn($acme, $inbox);

        $this->deliver(ReplyAddress::for($inbox, $conversation), 'ana-100@example.com');

        $conversations = $this->asTenant($acme, fn () => Conversation::with('messages')->get());

        $this->assertCount(1, $conversations, 'it must thread, not open a second conversation');
        $this->assertCount(2, $conversations->sole()->messages);
    }

    public function test_two_tenants_sharing_a_local_part_do_not_collide(): void
    {
        config(['mail_ingestion.reply_domain' => 'reply.example.net']);

        // The reason the inbox id is in the address at all. inboxes.address is
        // unique per tenant, so on one shared domain both of these would
        // otherwise be "support@reply.example.net" and the local part could not
        // say whose it was.
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        $acmeInbox = $this->inboxFor($acme, 'support@acme.test');
        $globexInbox = $this->inboxFor($globex, 'support@globex.test');

        $acmeConversation = $this->conversationIn($acme, $acmeInbox);
        $this->conversationIn($globex, $globexInbox);

        $this->deliver(ReplyAddress::for($acmeInbox, $acmeConversation), 'ana-101@example.com');

        $this->assertCount(
            2,
            $this->asTenant($acme, fn () => Conversation::sole()->messages),
            'the reply belongs to acme'
        );

        $this->assertCount(
            1,
            $this->asTenant($globex, fn () => Conversation::sole()->messages),
            'globex must be untouched'
        );
    }

    public function test_a_foreign_conversation_tag_still_cannot_cross_tenants(): void
    {
        config(['mail_ingestion.reply_domain' => 'reply.example.net']);

        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        $acmeInbox = $this->inboxFor($acme, 'support@acme.test');
        $globexInbox = $this->inboxFor($globex, 'support@globex.test');
        $foreign = $this->conversationIn($globex, $globexInbox);

        // acme's inbox, globex's conversation id. The tenant comes from the
        // inbox, so the tag must find nothing rather than reach across.
        $this->deliver("in{$acmeInbox->id}+c{$foreign->id}@reply.example.net", 'stranger-1@example.com');

        $this->assertCount(
            1,
            $this->asTenant($globex, fn () => Conversation::sole()->messages),
            'globex must not have gained the message'
        );

        $this->assertCount(
            1,
            $this->asTenant($acme, fn () => Conversation::all()),
            'it opens a fresh conversation in acme instead'
        );
    }

    public function test_addresses_issued_before_the_reply_domain_still_arrive(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $inbox = $this->inboxFor($acme, 'support@acme.test');
        $conversation = $this->conversationIn($acme, $inbox);

        // Issued while replies came back to the inbox itself...
        config(['mail_ingestion.reply_domain' => null]);
        $old = ReplyAddress::for($inbox, $conversation);

        // ...and answered after the setting changed. The old address is in
        // someone's mailbox and cannot be recalled, so it has to keep working.
        config(['mail_ingestion.reply_domain' => 'reply.example.net']);
        $this->deliver($old, 'ana-102@example.com');

        $conversations = $this->asTenant($acme, fn () => Conversation::with('messages')->get());

        $this->assertCount(1, $conversations, 'the old address must still thread');
        $this->assertCount(2, $conversations->sole()->messages);
    }

    public function test_an_unknown_address_on_the_reply_domain_is_unroutable(): void
    {
        config(['mail_ingestion.reply_domain' => 'reply.example.net']);

        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $this->inboxFor($acme, 'support@acme.test');

        $this->deliver('in999999+c1@reply.example.net', 'stranger-2@example.com');

        $this->assertSame(
            InboundEmail::STATUS_UNROUTABLE,
            InboundEmail::sole()->status,
            'a guessed inbox id must not resolve to anything'
        );
    }

    public function test_a_reply_to_a_merged_conversations_address_lands_on_the_winner(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);
        $inbox = $this->inboxFor($tenant, 'support@acme.test');

        // One contact, two threads — which is the situation a merge exists to
        // tidy up. Built here rather than through conversationIn() twice,
        // because that helper creates a contact and the address is unique.
        $winner = $this->conversationIn($tenant, $inbox);
        $loser = $this->asTenant($tenant, fn () => Conversation::factory()
            ->inInbox($inbox)
            ->from($winner->contact)
            ->create());

        // The merge has already happened; the customer never saw it.
        $this->asTenant(
            $tenant,
            fn () => $loser->forceFill(['merged_into_id' => $winner->getKey()])->save()
        );

        $before = $this->asTenant($tenant, fn () => $winner->messages()->count());

        // The address in their mailbox still names the conversation that is
        // now a tombstone. This is the entire reason that row is kept, and it
        // goes through the real pipeline rather than through resolveMerged().
        $this->deliver("support+c{$loser->id}@acme.test", 'merged-reply@example.com');

        $this->assertSame($before + 1, $this->asTenant($tenant, fn () => $winner->fresh()->messages()->count()));
        $this->assertSame(0, $this->asTenant($tenant, fn () => $loser->fresh()->messages()->count()));
    }
}
