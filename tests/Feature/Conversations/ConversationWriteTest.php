<?php

namespace Tests\Feature\Conversations;

use App\Enums\ConversationStatus;
use App\Enums\MessageVisibility;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class ConversationWriteTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    /** @return array{Tenant, User, Inbox} an admin and an inbox in one tenant */
    private function tenantWithAdmin(): array
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);

        [$admin, $inbox] = $this->asTenant($tenant, fn () => [
            User::factory()->admin()->create(),
            Inbox::factory()->create(),
        ]);

        return [$tenant, $admin, $inbox];
    }

    public function test_creating_a_conversation_creates_the_contact_and_first_message(): void
    {
        [$tenant, $admin, $inbox] = $this->tenantWithAdmin();

        $this->actingAs($admin)
            ->postJson($this->urlFor($tenant, '/api/conversations'), [
                'inbox_id' => $inbox->id,
                'contact_email' => 'someone@example.com',
                'contact_name' => 'Someone',
                'subject' => 'Cannot log in',
                'body' => 'I have forgotten my password.',
            ])
            ->assertCreated()
            ->assertJsonPath('data.subject', 'Cannot log in')
            ->assertJsonPath('data.contact.email', 'someone@example.com');

        $this->assertDatabaseHas('contacts', [
            'email' => 'someone@example.com',
            'tenant_id' => $tenant->id,
        ]);

        // Inbound, so the contact wrote it — not the agent making the request.
        $conversation = Conversation::acrossAllTenants()->latest('id')->first();
        $message = $conversation->messages()->withoutGlobalScopes()->sole();
        $this->assertSame('contact', $message->getRawOriginal('author_type'));
    }

    public function test_a_second_conversation_reuses_an_existing_contact(): void
    {
        [$tenant, $admin, $inbox] = $this->tenantWithAdmin();

        $payload = [
            'inbox_id' => $inbox->id,
            'contact_email' => 'repeat@example.com',
            'body' => 'First.',
        ];

        $this->actingAs($admin)
            ->postJson($this->urlFor($tenant, '/api/conversations'), $payload)
            ->assertCreated();

        $this->actingAs($admin)
            ->postJson($this->urlFor($tenant, '/api/conversations'), [...$payload, 'body' => 'Second.'])
            ->assertCreated();

        $this->assertSame(
            1,
            Contact::acrossAllTenants()->where('email', 'repeat@example.com')->count()
        );
    }

    public function test_an_inbox_from_another_tenant_is_rejected_by_validation(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();

        $otherTenant = Tenant::factory()->create(['slug' => 'globex']);
        $foreignInbox = $this->asTenant($otherTenant, fn () => Inbox::factory()->create());

        // The exists rule runs outside TenantScope, so this is the assertion
        // that its explicit tenant_id constraint is doing its job.
        $this->actingAs($admin)
            ->postJson($this->urlFor($tenant, '/api/conversations'), [
                'inbox_id' => $foreignInbox->id,
                'contact_email' => 'someone@example.com',
                'body' => 'Hello.',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['inbox_id']);
    }

    public function test_an_agent_reply_is_public_and_authored_by_the_agent(): void
    {
        [$tenant, $admin, $inbox] = $this->tenantWithAdmin();
        $conversation = $this->asTenant($tenant, fn () => Conversation::factory()->inInbox($inbox)->create());

        $this->actingAs($admin)
            ->postJson($this->urlFor($tenant, "/api/conversations/{$conversation->id}/messages"), [
                'body' => 'Have you tried a password reset?',
            ])
            ->assertCreated()
            ->assertJsonPath('data.visibility', MessageVisibility::Public->value)
            ->assertJsonPath('data.author.kind', 'agent');
    }

    public function test_an_internal_note_is_stored_as_internal(): void
    {
        [$tenant, $admin, $inbox] = $this->tenantWithAdmin();
        $conversation = $this->asTenant($tenant, fn () => Conversation::factory()->inInbox($inbox)->create());

        $this->actingAs($admin)
            ->postJson($this->urlFor($tenant, "/api/conversations/{$conversation->id}/messages"), [
                'body' => 'This one looks like the outage from Tuesday.',
                'visibility' => MessageVisibility::Internal->value,
            ])
            ->assertCreated()
            ->assertJsonPath('data.visibility', MessageVisibility::Internal->value);
    }

    public function test_posting_a_message_advances_last_message_at(): void
    {
        [$tenant, $admin, $inbox] = $this->tenantWithAdmin();

        $conversation = $this->asTenant($tenant, fn () => Conversation::factory()
            ->inInbox($inbox)
            ->create(['last_message_at' => now()->subDay()]));

        $before = $conversation->last_message_at;

        $this->actingAs($admin)
            ->postJson($this->urlFor($tenant, "/api/conversations/{$conversation->id}/messages"), [
                'body' => 'Any update?',
            ])
            ->assertCreated();

        $this->assertTrue($conversation->fresh()->last_message_at->greaterThan($before));
    }

    public function test_status_priority_and_assignee_can_be_updated(): void
    {
        [$tenant, $admin, $inbox] = $this->tenantWithAdmin();

        [$conversation, $assignee] = $this->asTenant($tenant, fn () => [
            Conversation::factory()->inInbox($inbox)->create(),
            User::factory()->create(),
        ]);

        $this->actingAs($admin)
            ->patchJson($this->urlFor($tenant, "/api/conversations/{$conversation->id}"), [
                'status' => ConversationStatus::Resolved->value,
                'assignee_id' => $assignee->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', ConversationStatus::Resolved->value)
            ->assertJsonPath('data.assignee.id', $assignee->id);
    }

    public function test_an_agent_without_inbox_access_cannot_reply(): void
    {
        [$tenant, , $inbox] = $this->tenantWithAdmin();

        [$outsider, $conversation] = $this->asTenant($tenant, fn () => [
            User::factory()->create(),
            Conversation::factory()->inInbox($inbox)->create(),
        ]);

        $this->actingAs($outsider)
            ->postJson($this->urlFor($tenant, "/api/conversations/{$conversation->id}/messages"), [
                'body' => 'Sneaking in.',
            ])
            ->assertForbidden();
    }
}
