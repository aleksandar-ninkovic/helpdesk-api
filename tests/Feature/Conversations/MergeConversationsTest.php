<?php

namespace Tests\Feature\Conversations;

use App\Enums\AuditAction;
use App\Enums\ConversationStatus;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\Message;
use App\Models\Tag;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Merging is the recovery mechanism the threading design leans on: mail is
 * never threaded by guessing at a subject, on the grounds that a split thread
 * is fixable and a wrong merge is not. These cover the fixing.
 *
 * The case that matters most is the tombstone. A merged-away conversation
 * keeps its row because its tagged reply address is already in someone's
 * mailbox, and a reply to it has to land on the winner.
 */
class MergeConversationsTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private Tenant $acme;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = Tenant::factory()->create(['slug' => 'acme', 'name' => 'Acme']);
    }

    /** @return array{User, Inbox, Contact} */
    private function agentInboxContact(): array
    {
        return $this->asTenant($this->acme, function () {
            $agent = User::factory()->admin()->create();
            $inbox = Inbox::factory()->create();
            $contact = Contact::factory()->create();

            return [$agent, $inbox, $contact];
        });
    }

    public function test_merging_moves_the_messages_onto_the_winner(): void
    {
        [$agent, $inbox, $contact] = $this->agentInboxContact();

        [$old, $new] = $this->asTenant($this->acme, function () use ($inbox, $contact) {
            $old = Conversation::factory()->create(['inbox_id' => $inbox->id, 'contact_id' => $contact->id]);
            $new = Conversation::factory()->create(['inbox_id' => $inbox->id, 'contact_id' => $contact->id]);
            Message::factory()->count(2)->create(['conversation_id' => $old->id]);
            Message::factory()->create(['conversation_id' => $new->id]);

            return [$old, $new];
        });

        $this->actingAs($agent)
            ->postJson($this->urlFor($this->acme, "/api/conversations/{$new->id}/merge"), [
                'into' => $old->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.id', $old->id);

        $this->assertSame(3, $old->messages()->count());
        $this->assertSame(0, $new->messages()->count());
    }

    public function test_the_merged_conversation_survives_as_a_pointer(): void
    {
        [$agent, $inbox, $contact] = $this->agentInboxContact();

        [$old, $new] = $this->asTenant($this->acme, fn () => [
            Conversation::factory()->create(['inbox_id' => $inbox->id, 'contact_id' => $contact->id]),
            Conversation::factory()->create(['inbox_id' => $inbox->id, 'contact_id' => $contact->id]),
        ]);

        $this->actingAs($agent)
            ->postJson($this->urlFor($this->acme, "/api/conversations/{$new->id}/merge"), ['into' => $old->id])
            ->assertOk();

        // Not deleted: its tagged reply address is already in a mailbox, and a
        // reply to it has to land somewhere real.
        $this->assertDatabaseHas('conversations', [
            'id' => $new->id,
            'merged_into_id' => $old->id,
            'status' => ConversationStatus::Closed->value,
        ]);
    }

    public function test_a_reply_to_the_merged_conversations_address_lands_on_the_winner(): void
    {
        [, $inbox, $contact] = $this->agentInboxContact();

        [$old, $new] = $this->asTenant($this->acme, fn () => [
            Conversation::factory()->create(['inbox_id' => $inbox->id, 'contact_id' => $contact->id]),
            Conversation::factory()->create(['inbox_id' => $inbox->id, 'contact_id' => $contact->id]),
        ]);

        $this->asTenant($this->acme, fn () => $new->forceFill(['merged_into_id' => $old->id])->save());

        // Resolved through the pointer rather than found directly — this is
        // the entire reason the row is kept.
        $resolved = $this->asTenant($this->acme, fn () => Conversation::find($new->id)->resolveMerged());

        $this->assertTrue($resolved->is($old));
    }

    public function test_a_merge_chain_resolves_to_the_end(): void
    {
        [, $inbox, $contact] = $this->agentInboxContact();

        [$a, $b, $c] = $this->asTenant($this->acme, fn () => [
            Conversation::factory()->create(['inbox_id' => $inbox->id, 'contact_id' => $contact->id]),
            Conversation::factory()->create(['inbox_id' => $inbox->id, 'contact_id' => $contact->id]),
            Conversation::factory()->create(['inbox_id' => $inbox->id, 'contact_id' => $contact->id]),
        ]);

        // A merged into B, then B merged into C — legitimate, and the address
        // handed out for A still has to reach C.
        $this->asTenant($this->acme, function () use ($a, $b, $c) {
            $a->forceFill(['merged_into_id' => $b->id])->save();
            $b->forceFill(['merged_into_id' => $c->id])->save();
        });

        $this->assertTrue(
            $this->asTenant($this->acme, fn () => Conversation::find($a->id)->resolveMerged())->is($c)
        );
    }

    public function test_a_cycle_does_not_hang(): void
    {
        [, $inbox, $contact] = $this->agentInboxContact();

        [$a, $b] = $this->asTenant($this->acme, fn () => [
            Conversation::factory()->create(['inbox_id' => $inbox->id, 'contact_id' => $contact->id]),
            Conversation::factory()->create(['inbox_id' => $inbox->id, 'contact_id' => $contact->id]),
        ]);

        // Not reachable through the endpoint, but this runs on the inbound mail
        // path where nobody is watching, so it has to terminate regardless.
        $this->asTenant($this->acme, function () use ($a, $b) {
            $a->forceFill(['merged_into_id' => $b->id])->save();
            $b->forceFill(['merged_into_id' => $a->id])->save();
        });

        $this->assertNotNull($this->asTenant($this->acme, fn () => Conversation::find($a->id)->resolveMerged()));
    }

    public function test_tags_from_both_conversations_survive(): void
    {
        [$agent, $inbox, $contact] = $this->agentInboxContact();

        [$old, $new] = $this->asTenant($this->acme, function () use ($inbox, $contact) {
            $old = Conversation::factory()->create(['inbox_id' => $inbox->id, 'contact_id' => $contact->id]);
            $new = Conversation::factory()->create(['inbox_id' => $inbox->id, 'contact_id' => $contact->id]);
            $old->tags()->attach(Tag::factory()->create(['name' => 'billing']));
            $new->tags()->attach(Tag::factory()->create(['name' => 'refund']));

            return [$old, $new];
        });

        $this->actingAs($agent)
            ->postJson($this->urlFor($this->acme, "/api/conversations/{$new->id}/merge"), ['into' => $old->id])
            ->assertOk();

        // Union, not replace: both were applied deliberately by someone.
        $names = $this->asTenant($this->acme, fn () => $old->fresh()->tags->pluck('name')->sort()->values()->all());

        $this->assertSame(['billing', 'refund'], $names);
    }

    public function test_a_merged_conversation_disappears_from_the_list(): void
    {
        [$agent, $inbox, $contact] = $this->agentInboxContact();

        [$old, $new] = $this->asTenant($this->acme, fn () => [
            Conversation::factory()->create(['inbox_id' => $inbox->id, 'contact_id' => $contact->id]),
            Conversation::factory()->create(['inbox_id' => $inbox->id, 'contact_id' => $contact->id]),
        ]);

        $this->actingAs($agent)
            ->postJson($this->urlFor($this->acme, "/api/conversations/{$new->id}/merge"), ['into' => $old->id])
            ->assertOk();

        // It holds no messages any more, so listing it would be listing an
        // empty thread.
        $ids = $this->actingAs($agent)
            ->getJson($this->urlFor($this->acme, '/api/conversations'))
            ->assertOk()
            ->json('data.*.id');

        $this->assertContains($old->id, $ids);
        $this->assertNotContains($new->id, $ids);
    }

    public function test_merging_is_audited(): void
    {
        [$agent, $inbox, $contact] = $this->agentInboxContact();

        [$old, $new] = $this->asTenant($this->acme, function () use ($inbox, $contact) {
            $old = Conversation::factory()->create(['inbox_id' => $inbox->id, 'contact_id' => $contact->id]);
            $new = Conversation::factory()->create(['inbox_id' => $inbox->id, 'contact_id' => $contact->id]);
            Message::factory()->create(['conversation_id' => $new->id]);

            return [$old, $new];
        });

        $this->actingAs($agent)
            ->postJson($this->urlFor($this->acme, "/api/conversations/{$new->id}/merge"), ['into' => $old->id])
            ->assertOk();

        $entry = AuditLog::acrossAllTenants()
            ->where('action', AuditAction::ConversationMerged)
            ->sole();

        $this->assertSame($old->id, $entry->subject_id);
        $this->assertSame($new->id, $entry->meta['merged_id']);
        $this->assertSame(1, $entry->meta['messages']);
    }

    public function test_a_conversation_cannot_be_merged_into_itself(): void
    {
        [$agent, $inbox, $contact] = $this->agentInboxContact();

        $conversation = $this->asTenant($this->acme, fn () => Conversation::factory()->create([
            'inbox_id' => $inbox->id, 'contact_id' => $contact->id,
        ]));

        $this->actingAs($agent)
            ->postJson($this->urlFor($this->acme, "/api/conversations/{$conversation->id}/merge"), [
                'into' => $conversation->id,
            ])
            ->assertStatus(422);
    }

    public function test_another_tenants_conversation_cannot_be_named_as_the_winner(): void
    {
        [$agent, $inbox, $contact] = $this->agentInboxContact();

        $globex = Tenant::factory()->create(['slug' => 'globex']);
        $theirs = $this->asTenant($globex, fn () => Conversation::factory()->create());

        $mine = $this->asTenant($this->acme, fn () => Conversation::factory()->create([
            'inbox_id' => $inbox->id, 'contact_id' => $contact->id,
        ]));

        // A validation failure rather than a 404 halfway through the merge:
        // exists() runs outside TenantScope, so the rule scopes tenant_id
        // itself.
        $this->actingAs($agent)
            ->postJson($this->urlFor($this->acme, "/api/conversations/{$mine->id}/merge"), [
                'into' => $theirs->id,
            ])
            ->assertStatus(422);

        $this->assertNull($mine->fresh()->merged_into_id);
    }

    public function test_an_agent_sees_the_contacts_other_open_conversations(): void
    {
        [$agent, $inbox, $contact] = $this->agentInboxContact();

        [$current, $other] = $this->asTenant($this->acme, function () use ($inbox, $contact) {
            return [
                Conversation::factory()->create([
                    'inbox_id' => $inbox->id, 'contact_id' => $contact->id,
                    'status' => ConversationStatus::Open,
                ]),
                Conversation::factory()->create([
                    'inbox_id' => $inbox->id, 'contact_id' => $contact->id,
                    'status' => ConversationStatus::Open,
                ]),
            ];
        });

        // The signal that makes merge discoverable without making it automatic.
        $this->actingAs($agent)
            ->getJson($this->urlFor($this->acme, "/api/conversations/{$current->id}/siblings"))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $other->id);
    }

    public function test_the_signal_ignores_closed_threads_and_other_contacts(): void
    {
        [$agent, $inbox, $contact] = $this->agentInboxContact();

        $current = $this->asTenant($this->acme, function () use ($inbox, $contact) {
            $current = Conversation::factory()->create([
                'inbox_id' => $inbox->id, 'contact_id' => $contact->id,
            ]);

            Conversation::factory()->create([
                'inbox_id' => $inbox->id, 'contact_id' => $contact->id,
                'status' => ConversationStatus::Closed,
            ]);

            Conversation::factory()->create([
                'inbox_id' => $inbox->id,
                'contact_id' => Contact::factory()->create()->id,
            ]);

            return $current;
        });

        // A finished thread is not a continuation candidate, and neither is
        // somebody else's.
        $this->actingAs($agent)
            ->getJson($this->urlFor($this->acme, "/api/conversations/{$current->id}/siblings"))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }
}
