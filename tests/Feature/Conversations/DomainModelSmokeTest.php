<?php

namespace Tests\Feature\Conversations;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class DomainModelSmokeTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    public function test_a_conversation_and_its_messages_build_within_one_tenant(): void
    {
        $tenant = Tenant::factory()->create();

        [$conversation, $message] = $this->asTenant($tenant, function () {
            $conversation = Conversation::factory()->create();
            $message = Message::factory()
                ->inConversation($conversation)
                ->fromContact($conversation->contact)
                ->create();

            return [$conversation, $message];
        });

        $this->assertSame($tenant->id, $conversation->tenant_id);
        $this->assertSame($tenant->id, $conversation->inbox->tenant_id);
        $this->assertSame($tenant->id, $conversation->contact->tenant_id);
        $this->assertSame($tenant->id, $message->tenant_id);

        // Morph map alias, not a class name.
        $this->assertSame('contact', $message->getRawOriginal('author_type'));
        $this->assertTrue($message->author->is($conversation->contact));

        // The created hook maintains the denormalised sort key.
        $this->assertTrue(
            $conversation->fresh()->last_message_at->equalTo($message->created_at)
        );
    }

    public function test_conversations_of_another_tenant_are_invisible_and_unfetchable(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        $acmeConversation = $this->asTenant($acme, fn () => Conversation::factory()->create());
        $globexConversation = $this->asTenant($globex, fn () => Conversation::factory()->create());

        $visible = $this->asTenant($acme, fn () => Conversation::all());

        $this->assertCount(1, $visible);
        $this->assertSame($acmeConversation->id, $visible->first()->id);

        $this->assertNull(
            $this->asTenant($acme, fn () => Conversation::find($globexConversation->id)),
            'guessing another tenant conversation id must not resolve'
        );
    }

    public function test_messages_of_another_tenant_are_invisible(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        $this->asTenant($acme, fn () => Message::factory()->create());
        $globexMessage = $this->asTenant($globex, fn () => Message::factory()->create());

        $this->assertCount(1, $this->asTenant($acme, fn () => Message::all()));
        $this->assertNull($this->asTenant($acme, fn () => Message::find($globexMessage->id)));
    }
}
