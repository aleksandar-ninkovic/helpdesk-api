<?php

namespace Tests\Feature\Conversations;

use App\Actions\RecordMessage;
use App\Enums\AuditAction;
use App\Enums\MessageVisibility;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Signatures are per inbox, set by an admin, and appended to the stored body.
 *
 * The exclusions matter more than the happy path: a sign-off on an internal
 * note, or on something a customer wrote, is the failure people notice.
 */
class SignatureTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private Tenant $acme;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        // Named explicitly: the factory generates a company name, and
        // {{tenant.name}} renders whatever it picked.
        $this->acme = Tenant::factory()->create(['slug' => 'acme', 'name' => 'Acme']);
    }

    /** @return array{User, Conversation} */
    private function agentAndConversation(?string $signature): array
    {
        return $this->asTenant($this->acme, function () use ($signature) {
            $agent = User::factory()->create(['name' => 'Ada Lovelace']);
            $inbox = Inbox::factory()->create(['signature' => $signature]);
            $inbox->members()->attach($agent);

            $conversation = Conversation::factory()->create([
                'inbox_id' => $inbox->id,
                'contact_id' => Contact::factory()->create(['name' => 'Ana Petrovic'])->id,
            ]);

            return [$agent, $conversation];
        });
    }

    public function test_a_public_reply_carries_the_inboxs_signature(): void
    {
        $this->acme->update(['support_phone' => '+381 11 555 0100']);

        [$agent, $conversation] = $this->agentAndConversation(
            "— {{agent.first_name}}, {{tenant.name}}\n{{tenant.support_phone}}"
        );

        $this->actingAs($agent)
            ->postJson($this->urlFor($this->acme, "/api/conversations/{$conversation->id}/messages"), [
                'body' => 'Refunded, sorry about that.',
            ])
            ->assertCreated();

        // In the stored body, not added on the way out: the message is the
        // record of what the customer received.
        $this->assertSame(
            "Refunded, sorry about that.\n\n— Ada, Acme\n+381 11 555 0100",
            $conversation->messages()->latest('id')->first()->body_text
        );
    }

    public function test_an_internal_note_gets_no_signature(): void
    {
        [$agent, $conversation] = $this->agentAndConversation('— {{agent.first_name}}');

        $this->actingAs($agent)
            ->postJson($this->urlFor($this->acme, "/api/conversations/{$conversation->id}/messages"), [
                'body' => 'Checking with billing.',
                'visibility' => MessageVisibility::Internal->value,
            ])
            ->assertCreated();

        // The company's phone number is not news to the person who works there.
        $this->assertSame(
            'Checking with billing.',
            $conversation->messages()->latest('id')->first()->body_text
        );
    }

    public function test_a_message_from_a_contact_gets_no_signature(): void
    {
        [, $conversation] = $this->agentAndConversation('— {{agent.first_name}}');

        // Ingestion runs through the same action, and a customer signing off
        // as the company would be absurd.
        $this->asTenant($this->acme, function () use ($conversation) {
            app(RecordMessage::class)(
                conversation: $conversation,
                author: $conversation->contact,
                body: 'Any update?',
            );
        });

        $this->assertSame(
            'Any update?',
            $conversation->messages()->latest('id')->first()->body_text
        );
    }

    public function test_an_inbox_without_a_signature_changes_nothing(): void
    {
        [$agent, $conversation] = $this->agentAndConversation(null);

        $this->actingAs($agent)
            ->postJson($this->urlFor($this->acme, "/api/conversations/{$conversation->id}/messages"), [
                'body' => 'Done.',
            ])
            ->assertCreated();

        // The ordinary starting state, and how a tenant opts out.
        $this->assertSame(
            'Done.',
            $conversation->messages()->latest('id')->first()->body_text
        );
    }

    public function test_editing_a_signature_does_not_rewrite_replies_already_sent(): void
    {
        [$agent, $conversation] = $this->agentAndConversation('— {{agent.first_name}}');

        $this->actingAs($agent)
            ->postJson($this->urlFor($this->acme, "/api/conversations/{$conversation->id}/messages"), [
                'body' => 'First.',
            ])
            ->assertCreated();

        $this->asTenant(
            $this->acme,
            fn () => $conversation->inbox->update(['signature' => '— The Acme Team'])
        );

        // Correct rather than a limitation: the stored body is what was sent,
        // and what was sent does not change because a template did.
        $this->assertSame(
            "First.\n\n— Ada",
            $conversation->messages()->latest('id')->first()->body_text
        );
    }

    public function test_an_admin_can_set_a_signature_and_it_is_audited(): void
    {
        $admin = $this->asTenant($this->acme, fn () => User::factory()->admin()->create());
        $inbox = $this->asTenant($this->acme, fn () => Inbox::factory()->create());

        $this->actingAs($admin)
            ->patchJson($this->urlFor($this->acme, "/api/inboxes/{$inbox->id}"), [
                'signature' => '— {{agent.first_name}}, {{tenant.name}}',
            ])
            ->assertOk()
            ->assertJsonPath('data.signature', '— {{agent.first_name}}, {{tenant.name}}');

        // Signature is the tenant's wording in front of customers, so a change
        // to it belongs in the log alongside the other inbox edits.
        $entry = AuditLog::acrossAllTenants()
            ->where('action', AuditAction::InboxUpdated)
            ->sole();

        $this->assertContains('signature', $entry->meta['fields']);
    }

    public function test_an_agent_may_not_set_a_signature(): void
    {
        [$agent, $conversation] = $this->agentAndConversation(null);

        // The wording a customer reads is the tenant's, which is the same
        // argument that makes shared canned responses admin-only.
        $this->actingAs($agent)
            ->patchJson($this->urlFor($this->acme, "/api/inboxes/{$conversation->inbox_id}"), [
                'signature' => '— whatever I like',
            ])
            ->assertForbidden();
    }

    public function test_the_composer_can_preview_what_will_be_appended(): void
    {
        [$agent, $conversation] = $this->agentAndConversation('— {{agent.first_name}}, {{tenant.name}}');

        // A signature an agent cannot see is one they cannot notice is wrong,
        // and it lands in the record rather than in a draft.
        $this->actingAs($agent)
            ->getJson($this->urlFor($this->acme, "/api/conversations/{$conversation->id}/signature"))
            ->assertOk()
            ->assertJsonPath('data.signature', '— Ada, Acme');
    }

    public function test_the_preview_is_null_when_there_is_nothing_to_append(): void
    {
        [$agent, $conversation] = $this->agentAndConversation(null);

        // Null rather than an empty string, so the composer can tell "nothing
        // is appended" from "something renders as blank".
        $this->actingAs($agent)
            ->getJson($this->urlFor($this->acme, "/api/conversations/{$conversation->id}/signature"))
            ->assertOk()
            ->assertJsonPath('data.signature', null);
    }
}
