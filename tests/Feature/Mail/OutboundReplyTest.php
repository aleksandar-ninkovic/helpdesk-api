<?php

namespace Tests\Feature\Mail;

use App\Actions\RecordMessage;
use App\Enums\MessageVisibility;
use App\Jobs\ProcessInboundEmail;
use App\Mail\ConversationReply;
use App\Mail\Ingestion\ReplyAddress;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\InboundEmail;
use App\Models\Inbox;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class OutboundReplyTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private Tenant $acme;

    private Inbox $support;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->acme = Tenant::factory()->create(['slug' => 'acme']);
        $this->support = $this->asTenant(
            $this->acme,
            fn () => Inbox::factory()->create(['name' => 'Support', 'address' => 'support@acme.test'])
        );
    }

    private function conversationWithInbound(): Conversation
    {
        return $this->asTenant($this->acme, function () {
            $contact = Contact::factory()->create(['email' => 'ana@example.com']);
            $conversation = Conversation::factory()->inInbox($this->support)->from($contact)->create();

            Message::factory()
                ->inConversation($conversation)
                ->fromContact($contact)
                ->create(['source_message_id' => 'ana-001@example.com']);

            return $conversation;
        });
    }

    private function agentReply(Conversation $conversation, ?MessageVisibility $visibility = null): Message
    {
        return $this->asTenant($this->acme, function () use ($conversation, $visibility) {
            $agent = User::factory()->create();

            return app(RecordMessage::class)(
                conversation: $conversation,
                author: $agent,
                body: 'Checked the logs — they are bouncing at your end.',
                visibility: $visibility ?? MessageVisibility::Public,
            );
        });
    }

    public function test_a_public_agent_reply_is_sent_to_the_contact(): void
    {
        Mail::fake();
        $conversation = $this->conversationWithInbound();

        $this->agentReply($conversation);

        Mail::assertSent(ConversationReply::class, fn (ConversationReply $mail) => $mail->hasTo('ana@example.com'));
    }

    public function test_an_internal_note_is_never_sent(): void
    {
        Mail::fake();
        $conversation = $this->conversationWithInbound();

        $this->agentReply($conversation, MessageVisibility::Internal);

        Mail::assertNothingSent();
    }

    public function test_an_inbound_message_is_not_echoed_back(): void
    {
        Mail::fake();
        $conversation = $this->conversationWithInbound();

        // Authored by the contact. Sending here would mail people their own
        // words back, and each send could beget another.
        $this->asTenant($this->acme, fn () => app(RecordMessage::class)(
            conversation: $conversation,
            author: $conversation->contact,
            body: 'Any update?',
        ));

        Mail::assertNothingSent();
    }

    public function test_the_reply_carries_threading_headers_and_a_tagged_reply_to(): void
    {
        // Deliberately not Mail::fake() here. Faking would let this assert on
        // the Mailable's own properties, which is how an earlier version of
        // this test passed while In-Reply-To was never rendered at all. The
        // array transport builds the real message, so these are the headers a
        // mail client would receive.
        config(['mail.default' => 'array']);

        $conversation = $this->conversationWithInbound();
        $reply = $this->agentReply($conversation);

        $sent = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $sent);

        $headers = $sent[0]->getOriginalMessage()->getHeaders();
        $value = fn (string $name) => $headers->get($name)?->getBodyAsString();

        $this->assertSame('Support <support@acme.test>', $value('From'));
        $this->assertSame(
            ReplyAddress::for($this->support, $conversation),
            $headers->get('Reply-To')->getBody()[0]->getAddress()
        );

        // The two directions meet here: this id is on the message row, so a
        // reply quoting it threads back onto this conversation.
        $this->assertSame("<{$reply->fresh()->source_message_id}>", $value('Message-ID'));

        $this->assertSame('<ana-001@example.com>', $value('In-Reply-To'));
        $this->assertSame('<ana-001@example.com>', $value('References'));
        $this->assertStringStartsWith('Re: ', $value('Subject'));
    }

    public function test_our_message_id_is_stored_so_a_reply_can_match_it(): void
    {
        Mail::fake();
        $conversation = $this->conversationWithInbound();

        $reply = $this->agentReply($conversation);

        // The hinge between the two directions: ingestion matches inbound
        // References against this column, which only ever holds anything
        // because sending put it here.
        $this->assertNotNull($reply->fresh()->source_message_id);
    }

    public function test_delivery_is_recorded_on_success(): void
    {
        Mail::fake();
        $conversation = $this->conversationWithInbound();

        $reply = $this->agentReply($conversation);

        $this->assertNotNull($reply->fresh()->delivered_at);
        $this->assertNull($reply->fresh()->delivery_error);
    }

    public function test_a_failure_is_recorded_on_the_message(): void
    {
        Mail::shouldReceive('to->send')->andThrow(new \RuntimeException('smtp is down'));
        $conversation = $this->conversationWithInbound();

        // Rethrown so the queue retries, but recorded first so an agent can be
        // told rather than left believing it arrived.
        $this->expectException(\RuntimeException::class);

        try {
            $reply = $this->agentReply($conversation);
        } finally {
            $message = $this->asTenant($this->acme, fn () => Message::latest('id')->first());
            $this->assertNull($message->delivered_at);
            $this->assertStringContainsString('smtp is down', (string) $message->delivery_error);
        }
    }

    public function test_a_reply_to_the_tagged_address_threads_without_any_headers(): void
    {
        Mail::fake();
        $conversation = $this->conversationWithInbound();
        $tagged = ReplyAddress::for($this->support, $conversation);

        // No In-Reply-To, no References — the case where header threading has
        // nothing to work with and the tag is the only signal.
        $raw = implode("\r\n", [
            'From: Ana Petrovic <ana@example.com>',
            "To: {$tagged}",
            'Subject: Anything at all',
            'Message-ID: <ana-999@example.com>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=utf-8',
            '',
            'Replying from a client that strips threading headers.',
        ]);

        ProcessInboundEmail::dispatchSync(InboundEmail::create([
            'raw' => $raw,
            'message_id' => 'ana-999@example.com',
            'status' => InboundEmail::STATUS_PENDING,
        ]));

        $conversations = $this->asTenant($this->acme, fn () => Conversation::with('messages')->get());

        $this->assertCount(1, $conversations, 'the tag alone must be enough to thread');
        // The original inbound plus this one — no second conversation.
        $this->assertCount(2, $conversations->sole()->messages);
    }

    public function test_a_tag_naming_another_tenants_conversation_does_not_cross_over(): void
    {
        Mail::fake();
        $globex = Tenant::factory()->create(['slug' => 'globex']);
        $foreign = $this->asTenant($globex, fn () => Conversation::factory()->create());

        // Addressed to acme's inbox, but tagged with a globex conversation id.
        $raw = implode("\r\n", [
            'From: Stranger <stranger@example.com>',
            "To: support+c{$foreign->id}@acme.test",
            'Subject: Guessing at ids',
            'Message-ID: <stranger-001@example.com>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=utf-8',
            '',
            'Should not reach globex.',
        ]);

        ProcessInboundEmail::dispatchSync(InboundEmail::create([
            'raw' => $raw,
            'message_id' => 'stranger-001@example.com',
            'status' => InboundEmail::STATUS_PENDING,
        ]));

        $this->assertCount(
            0,
            $this->asTenant($globex, fn () => Conversation::with('messages')->sole()->messages),
            'the tagged conversation in globex must not have gained the message'
        );

        // It landed in acme instead, as a conversation of its own — the tag
        // was ignored because it names nothing visible from this tenant.
        $this->assertCount(1, $this->asTenant($this->acme, fn () => Conversation::all()));
    }

    public function test_an_unrecognised_tag_falls_back_to_header_threading(): void
    {
        Mail::fake();
        $conversation = $this->conversationWithInbound();

        // A plus address is something people use for their own filtering, so an
        // unfamiliar tag is not an error — it just isn't a signal.
        $raw = implode("\r\n", [
            'From: Ana Petrovic <ana@example.com>',
            'To: support+newsletters@acme.test',
            'Subject: Re: something',
            'Message-ID: <ana-998@example.com>',
            'References: <ana-001@example.com>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=utf-8',
            '',
            'Tagged for my own filing, not yours.',
        ]);

        ProcessInboundEmail::dispatchSync(InboundEmail::create([
            'raw' => $raw,
            'message_id' => 'ana-998@example.com',
            'status' => InboundEmail::STATUS_PENDING,
        ]));

        $conversations = $this->asTenant($this->acme, fn () => Conversation::with('messages')->get());

        $this->assertCount(1, $conversations, 'the header chain should still have threaded it');
    }
}
