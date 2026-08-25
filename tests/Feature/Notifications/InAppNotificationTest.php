<?php

namespace Tests\Feature\Notifications;

use App\Actions\RecordMessage;
use App\Enums\MessageVisibility;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\Notification;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Notifications reach an agent in the app, and only reach their inbox if they
 * asked for that.
 *
 * The tenant column on the notifications table is the part worth testing hard.
 * Laravel's own table has none, so isolation would otherwise rest on every
 * query happening to go through the authenticated user — which is exactly the
 * assumption that produced the central-domain leak.
 */
class InAppNotificationTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private Tenant $acme;

    protected function setUp(): void
    {
        parent::setUp();

        // The array transport rather than Mail::fake(): notification mail goes
        // out through the mail *channel*, not Mail::send(), so a mail fake
        // records nothing and an assertion against it passes while saying
        // nothing at all.
        config(['mail.default' => 'array']);

        $this->acme = Tenant::factory()->create(['slug' => 'acme', 'name' => 'Acme']);
    }

    /** @return Collection<int, object> what actually left through the transport */
    private function sentMail(): Collection
    {
        return Mail::mailer()->getSymfonyTransport()->messages();
    }

    /** @return array{User, Conversation} an agent staffed on the conversation's inbox */
    private function agentWithConversation(Tenant $tenant): array
    {
        return $this->asTenant($tenant, function () {
            $agent = User::factory()->create();
            $inbox = Inbox::factory()->create();
            $inbox->members()->attach($agent);

            $conversation = Conversation::factory()->create([
                'inbox_id' => $inbox->id,
                'contact_id' => Contact::factory()->create()->id,
            ]);

            return [$agent, $conversation];
        });
    }

    private function inboundMessage(Tenant $tenant, Conversation $conversation): void
    {
        $this->asTenant($tenant, fn () => app(RecordMessage::class)(
            conversation: $conversation,
            author: $conversation->contact,
            body: 'Any update on this?',
        ));
    }

    public function test_a_new_message_notifies_the_agent_in_the_app(): void
    {
        [$agent, $conversation] = $this->agentWithConversation($this->acme);

        $this->inboundMessage($this->acme, $conversation);

        $response = $this->actingAs($agent)
            ->getJson($this->urlFor($this->acme, '/api/notifications'))
            ->assertOk();

        $response->assertJsonPath('meta.unread', 1);
        $response->assertJsonPath('data.0.conversation_id', $conversation->id);
    }

    public function test_no_email_is_sent_unless_the_agent_asked_for_one(): void
    {
        [, $conversation] = $this->agentWithConversation($this->acme);

        $this->inboundMessage($this->acme, $conversation);

        // Off by default: an agent lives in the app, and mailing them about
        // something on their screen is noise.
        $this->assertCount(0, $this->sentMail());
    }

    public function test_an_agent_who_opts_in_gets_the_email_as_well(): void
    {
        [$agent, $conversation] = $this->agentWithConversation($this->acme);

        $this->asTenant($this->acme, fn () => $agent->update(['email_notifications' => true]));

        $this->inboundMessage($this->acme, $conversation);

        // Still in the app as well — opting in adds a channel rather than
        // swapping one for the other.
        $this->assertSame(1, $this->asTenant($this->acme, fn () => $agent->notifications()->count()));
        $this->assertCount(1, $this->sentMail());
    }

    public function test_notifications_are_stamped_with_the_tenant(): void
    {
        [$agent, $conversation] = $this->agentWithConversation($this->acme);

        $this->inboundMessage($this->acme, $conversation);

        // Written by the framework's database channel, through the overridden
        // relation — which is the only reason tenant_id is set at all.
        $this->assertDatabaseHas('notifications', [
            'tenant_id' => $this->acme->id,
            'notifiable_id' => $agent->id,
            'notifiable_type' => 'user',
        ]);
    }

    public function test_one_tenants_notifications_are_invisible_to_another(): void
    {
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        [, $acmeConversation] = $this->agentWithConversation($this->acme);
        [$globexAgent] = $this->agentWithConversation($globex);

        $this->inboundMessage($this->acme, $acmeConversation);

        $response = $this->actingAs($globexAgent)
            ->getJson($this->urlFor($globex, '/api/notifications'))
            ->assertOk();

        $response->assertJsonPath('meta.unread', 0);
        $response->assertJsonCount(0, 'data');
        $this->assertSame(1, Notification::acrossAllTenants()->count());
    }

    public function test_the_payload_carries_no_message_body(): void
    {
        [$agent, $conversation] = $this->agentWithConversation($this->acme);

        $this->inboundMessage($this->acme, $conversation);

        // Ids and a name, resolved rather than copied. That is what keeps this
        // table out of the personal-data inventory.
        $data = $this->asTenant($this->acme, fn () => $agent->notifications()->sole()->data);

        $this->assertSame(
            ['conversation_id', 'subject', 'author_name', 'visibility'],
            array_keys($data)
        );
        $this->assertStringNotContainsString('Any update', json_encode($data) ?: '');
    }

    public function test_opening_the_list_marks_everything_read(): void
    {
        [$agent, $conversation] = $this->agentWithConversation($this->acme);

        $this->inboundMessage($this->acme, $conversation);

        $this->actingAs($agent)
            ->postJson($this->urlFor($this->acme, '/api/notifications/read'))
            ->assertNoContent();

        $this->actingAs($agent)
            ->getJson($this->urlFor($this->acme, '/api/notifications'))
            ->assertOk()
            ->assertJsonPath('meta.unread', 0);
    }

    public function test_a_notification_for_an_unreachable_conversation_is_not_listed(): void
    {
        [$agent, $conversation] = $this->agentWithConversation($this->acme);

        $this->inboundMessage($this->acme, $conversation);

        // Merged away after the notification was written. Linking to a
        // tombstone would send the agent to an empty thread.
        $this->asTenant($this->acme, function () use ($conversation) {
            $other = Conversation::factory()->create([
                'inbox_id' => $conversation->inbox_id,
                'contact_id' => $conversation->contact_id,
            ]);
            $conversation->forceFill(['merged_into_id' => $other->id])->save();
        });

        $this->actingAs($agent)
            ->getJson($this->urlFor($this->acme, '/api/notifications'))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_an_internal_note_notifies_colleagues_but_not_its_author(): void
    {
        [$agent, $conversation] = $this->agentWithConversation($this->acme);

        $colleague = $this->asTenant($this->acme, function () use ($conversation) {
            $colleague = User::factory()->create();
            $conversation->inbox->members()->attach($colleague);

            return $colleague;
        });

        $this->asTenant($this->acme, fn () => app(RecordMessage::class)(
            conversation: $conversation,
            author: $agent,
            body: 'Checking with billing.',
            visibility: MessageVisibility::Internal,
        ));

        $this->assertSame(0, $this->asTenant($this->acme, fn () => $agent->notifications()->count()));
        $this->assertSame(1, $this->asTenant($this->acme, fn () => $colleague->notifications()->count()));
    }
}
