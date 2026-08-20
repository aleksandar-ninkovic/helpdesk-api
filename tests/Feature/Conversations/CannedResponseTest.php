<?php

namespace Tests\Feature\Conversations;

use App\Models\CannedResponse;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class CannedResponseTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private Tenant $acme;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->acme = Tenant::factory()->create(['slug' => 'acme']);
    }

    private function agent(): User
    {
        return $this->asTenant($this->acme, fn () => User::factory()->create(['name' => 'Marko Ilic']));
    }

    private function admin(): User
    {
        return $this->asTenant($this->acme, fn () => User::factory()->admin()->create());
    }

    private function url(string $path): string
    {
        return $this->urlFor($this->acme, $path);
    }

    /**
     * A conversation this agent may actually reply to.
     *
     * Rendering is authorized against the conversation, not the response, so
     * an agent outside the inbox is refused before any of this matters.
     */
    private function conversationFor(User $agent, ?Contact $contact = null, array $attributes = []): Conversation
    {
        return $this->asTenant($this->acme, function () use ($agent, $contact, $attributes) {
            $inbox = Inbox::factory()->create(['name' => 'Support']);
            $agent->inboxes()->attach($inbox);

            $conversation = Conversation::factory()->inInbox($inbox);

            return ($contact === null ? $conversation : $conversation->from($contact))->create($attributes);
        });
    }

    public function test_an_agent_sees_shared_responses_and_their_own(): void
    {
        $mine = $this->agent();
        $someone = $this->agent();

        $this->asTenant($this->acme, function () use ($mine, $someone) {
            CannedResponse::factory()->create(['name' => 'Shared one']);
            CannedResponse::factory()->ownedBy($mine->id)->create(['name' => 'Mine', 'shortcode' => 'mine']);
            CannedResponse::factory()->ownedBy($someone->id)->create(['name' => 'Theirs', 'shortcode' => 'theirs']);
        });

        $response = $this->actingAs($mine)->getJson($this->url('/api/canned-responses'))->assertOk();

        // Another agent's private shorthand is nobody else's business — not
        // secret, just noise, and it would be noise that grows with headcount.
        $response->assertJsonCount(2, 'data');
        $this->assertSame(
            ['Shared one', 'Mine'],
            array_column($response->json('data'), 'name')
        );
    }

    public function test_an_admins_own_list_excludes_other_agents_personal_responses(): void
    {
        $agent = $this->agent();
        $this->asTenant($this->acme, fn () => CannedResponse::factory()->ownedBy($agent->id)->create());

        // The default list feeds the composer picker. Filling it with every
        // colleague's shorthand would make it useless for its actual job.
        $this->actingAs($this->admin())
            ->getJson($this->url('/api/canned-responses'))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_an_admin_may_ask_for_every_response_in_the_tenant(): void
    {
        $agent = $this->agent();
        $this->asTenant($this->acme, fn () => CannedResponse::factory()
            ->ownedBy($agent->id)
            ->create(['name' => 'Their shorthand']));

        $response = $this->actingAs($this->admin())
            ->getJson($this->url('/api/canned-responses?all=1'))
            ->assertOk();

        // Asked for explicitly, on the management screen, so a good snippet
        // can be found and promoted.
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.owner_name', 'Marko Ilic');
        $response->assertJsonPath('data.0.promotable', true);
    }

    public function test_an_agent_asking_for_everything_still_gets_their_own(): void
    {
        $someone = $this->agent();
        $mine = $this->agent();

        $this->asTenant($this->acme, fn () => CannedResponse::factory()->ownedBy($someone->id)->create());

        // The parameter is honoured only for those allowed it; asking without
        // the permission is not an error, it just changes nothing.
        $this->actingAs($mine)
            ->getJson($this->url('/api/canned-responses?all=1'))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_an_admin_promotes_a_personal_response_to_shared(): void
    {
        $agent = $this->agent();
        $theirs = $this->asTenant($this->acme, fn () => CannedResponse::factory()
            ->ownedBy($agent->id)
            ->create(['name' => 'Good wording']));

        $this->actingAs($this->admin())
            ->postJson($this->url("/api/canned-responses/{$theirs->id}/promote"))
            ->assertOk()
            ->assertJsonPath('data.shared', true);

        // A move, not a copy: the author still has it, because a shared
        // response is visible to everyone — and there is no second copy to
        // drift out of step.
        $this->assertSame(1, $this->asTenant($this->acme, fn () => CannedResponse::count()));
        $this->actingAs($agent)
            ->getJson($this->url('/api/canned-responses'))
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Good wording');
    }

    public function test_an_agent_may_not_promote(): void
    {
        $agent = $this->agent();
        $mine = $this->asTenant($this->acme, fn () => CannedResponse::factory()->ownedBy($agent->id)->create());

        $this->actingAs($agent)
            ->postJson($this->url("/api/canned-responses/{$mine->id}/promote"))
            ->assertForbidden();
    }

    public function test_an_admin_may_not_rewrite_someone_elses_personal_response(): void
    {
        $agent = $this->agent();
        $theirs = $this->asTenant($this->acme, fn () => CannedResponse::factory()->ownedBy($agent->id)->create());

        // Promotion is deliberately narrower than editing: deciding a snippet
        // should be everyone's is not the same as rewriting someone's drafts.
        $this->actingAs($this->admin())
            ->patchJson($this->url("/api/canned-responses/{$theirs->id}"), [
                'name' => 'Rewritten', 'body' => 'Different.',
            ])
            ->assertForbidden();
    }

    public function test_an_agent_may_create_a_personal_response(): void
    {
        $agent = $this->agent();

        $this->actingAs($agent)
            ->postJson($this->url('/api/canned-responses'), [
                'name' => 'My shorthand',
                'body' => 'Thanks, looking into it.',
                'shortcode' => 'look',
            ])
            ->assertCreated()
            ->assertJsonPath('data.shared', false);

        $this->assertSame(
            $agent->id,
            $this->asTenant($this->acme, fn () => CannedResponse::sole()->user_id)
        );
    }

    public function test_an_agent_may_not_create_a_shared_response(): void
    {
        // A shared response is the tenant's voice. Letting any agent add one
        // changes what every colleague sends without them knowing.
        $this->actingAs($this->agent())
            ->postJson($this->url('/api/canned-responses'), [
                'name' => 'Official policy',
                'body' => 'We never issue refunds.',
                'shared' => true,
            ])
            ->assertForbidden();
    }

    public function test_an_admin_may_create_a_shared_response(): void
    {
        $this->actingAs($this->admin())
            ->postJson($this->url('/api/canned-responses'), [
                'name' => 'Refund policy',
                'body' => 'Refunds take five working days.',
                'shared' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.shared', true);
    }

    public function test_an_agent_may_not_edit_a_shared_response(): void
    {
        $shared = $this->asTenant($this->acme, fn () => CannedResponse::factory()->create());

        $this->actingAs($this->agent())
            ->patchJson($this->url("/api/canned-responses/{$shared->id}"), [
                'name' => 'Rewritten',
                'body' => 'Something else entirely.',
            ])
            ->assertForbidden();
    }

    public function test_an_agent_may_not_edit_someone_elses_personal_response(): void
    {
        $someone = $this->agent();
        $theirs = $this->asTenant($this->acme, fn () => CannedResponse::factory()->ownedBy($someone->id)->create());

        $this->actingAs($this->agent())
            ->patchJson($this->url("/api/canned-responses/{$theirs->id}"), [
                'name' => 'Rewritten',
                'body' => 'Something else entirely.',
            ])
            ->assertForbidden();
    }

    public function test_editing_a_response_without_changing_its_shortcode_is_allowed(): void
    {
        $agent = $this->agent();
        $mine = $this->asTenant($this->acme, fn () => CannedResponse::factory()
            ->ownedBy($agent->id)
            ->create(['shortcode' => 'refund']));

        // The uniqueness rule has to ignore the record being edited, or every
        // save collides with the row it is updating — which is exactly what
        // happened, because the rule looked the route parameter up under the
        // wrong name and ignored nothing.
        $this->actingAs($agent)
            ->patchJson($this->url("/api/canned-responses/{$mine->id}"), [
                'name' => 'Refined wording',
                'body' => 'Refunds take five working days.',
                'shortcode' => 'refund',
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Refined wording');
    }

    public function test_editing_onto_a_shortcode_someone_else_holds_is_still_refused(): void
    {
        $agent = $this->agent();

        [$first, $second] = $this->asTenant($this->acme, fn () => [
            CannedResponse::factory()->ownedBy($agent->id)->create(['shortcode' => 'refund']),
            CannedResponse::factory()->ownedBy($agent->id)->create(['shortcode' => 'delay']),
        ]);

        // Ignoring the edited row must not turn the rule off entirely.
        $this->actingAs($agent)
            ->patchJson($this->url("/api/canned-responses/{$second->id}"), [
                'name' => 'Clashing', 'body' => 'Text.', 'shortcode' => 'refund',
            ])
            ->assertStatus(422);

        $this->assertSame('refund', $first->fresh()->shortcode);
    }

    public function test_publishing_a_personal_response_needs_the_shared_permission(): void
    {
        $agent = $this->agent();
        $mine = $this->asTenant($this->acme, fn () => CannedResponse::factory()->ownedBy($agent->id)->create());

        // Owning it is permission to edit it, not to publish it to everyone.
        // Without this check an agent could reach the shared set in two steps
        // having been refused in one.
        $this->actingAs($agent)
            ->patchJson($this->url("/api/canned-responses/{$mine->id}"), [
                'name' => 'Now official',
                'body' => 'Speaking for the company.',
                'shared' => true,
            ])
            ->assertForbidden();
    }

    public function test_a_shortcode_may_repeat_across_agents_but_not_within_one(): void
    {
        $mine = $this->agent();
        $someone = $this->agent();

        $this->asTenant($this->acme, fn () => CannedResponse::factory()
            ->ownedBy($someone->id)
            ->create(['shortcode' => 'refund']));

        // Someone else's shorthand doesn't occupy mine.
        $this->actingAs($mine)
            ->postJson($this->url('/api/canned-responses'), [
                'name' => 'My refund note', 'body' => 'Five days.', 'shortcode' => 'refund',
            ])
            ->assertCreated();

        // But my own does.
        $this->actingAs($mine)
            ->postJson($this->url('/api/canned-responses'), [
                'name' => 'Another', 'body' => 'Also five days.', 'shortcode' => 'refund',
            ])
            ->assertStatus(422);
    }

    public function test_two_shared_responses_may_not_share_a_shortcode(): void
    {
        $admin = $this->admin();

        $this->asTenant($this->acme, fn () => CannedResponse::factory()->create(['shortcode' => 'refund']));

        // The case a unique index would miss: MySQL treats the NULL user_id
        // on each row as distinct, so the database would allow both.
        $this->actingAs($admin)
            ->postJson($this->url('/api/canned-responses'), [
                'name' => 'Second', 'body' => 'Different wording.', 'shortcode' => 'refund', 'shared' => true,
            ])
            ->assertStatus(422);
    }

    public function test_placeholders_are_filled_from_the_conversation(): void
    {
        $agent = $this->agent();

        $contact = $this->asTenant($this->acme, fn () => Contact::factory()->create([
            'name' => 'Ana Petrovic', 'email' => 'ana@example.com',
        ]));

        $conversation = $this->conversationFor($agent, $contact, ['subject' => 'Refund please']);

        $canned = $this->asTenant($this->acme, fn () => CannedResponse::factory()->create([
            'body' => 'Hi {{contact.first_name}}, about "{{conversation.subject}}" — {{agent.first_name}}',
        ]));

        $this->actingAs($agent)
            ->getJson($this->url("/api/conversations/{$conversation->id}/canned-responses/{$canned->id}"))
            ->assertOk()
            ->assertJsonPath('data.body', 'Hi Ana, about "Refund please" — Marko');
    }

    public function test_a_contact_with_no_name_still_gets_greeted(): void
    {
        $agent = $this->agent();

        $contact = $this->asTenant($this->acme, fn () => Contact::factory()->create([
            'name' => null, 'email' => 'ana@example.com',
        ]));

        $conversation = $this->conversationFor($agent, $contact);

        $canned = $this->asTenant($this->acme, fn () => CannedResponse::factory()->create([
            'body' => 'Hi {{contact.first_name}}.',
        ]));

        // Mail gives you an address and not always a name. "Hi ," would be
        // worse than anything, and the local part beats "there" for someone
        // who has written in before.
        $this->actingAs($agent)
            ->getJson($this->url("/api/conversations/{$conversation->id}/canned-responses/{$canned->id}"))
            ->assertOk()
            ->assertJsonPath('data.body', 'Hi ana.');
    }

    public function test_an_unknown_placeholder_is_removed_rather_than_sent(): void
    {
        $agent = $this->agent();

        $conversation = $this->conversationFor($agent);

        $canned = $this->asTenant($this->acme, fn () => CannedResponse::factory()->create([
            'body' => 'Hello.{{contact.shoe_size}}',
        ]));

        // A typo, or a token removed since the response was written. The agent
        // sees the gap in the preview; a customer never sees the braces.
        $this->actingAs($agent)
            ->getJson($this->url("/api/conversations/{$conversation->id}/canned-responses/{$canned->id}"))
            ->assertOk()
            ->assertJsonPath('data.body', 'Hello.');
    }

    public function test_rendering_someone_elses_personal_response_is_not_found(): void
    {
        $someone = $this->agent();
        $mine = $this->agent();

        $conversation = $this->conversationFor($mine);
        $theirs = $this->asTenant(
            $this->acme,
            fn () => CannedResponse::factory()->ownedBy($someone->id)->create()
        );

        $this->actingAs($mine)
            ->getJson($this->url("/api/conversations/{$conversation->id}/canned-responses/{$theirs->id}"))
            ->assertNotFound();
    }

    public function test_the_advertised_placeholders_are_exactly_the_substituted_ones(): void
    {
        $agent = $this->agent();
        $conversation = $this->conversationFor($agent);

        $advertised = $this->actingAs($agent)
            ->getJson($this->url('/api/canned-responses/placeholders'))
            ->assertOk()
            ->json('data');

        // A token offered in the editor but not filled in renders as nothing,
        // which reads as a broken reply rather than as two lists that drifted.
        // Every advertised token is rendered here and must leave no braces.
        $canned = $this->asTenant($this->acme, fn () => CannedResponse::factory()->create([
            'body' => implode(' ', array_map(fn ($token) => '{{'.$token.'}}', $advertised)),
        ]));

        $body = $this->actingAs($agent)
            ->getJson($this->url("/api/conversations/{$conversation->id}/canned-responses/{$canned->id}"))
            ->assertOk()
            ->json('data.body');

        $this->assertStringNotContainsString('{{', (string) $body);
    }

    public function test_the_tenants_published_details_fill_their_tokens(): void
    {
        $this->acme->update([
            'legal_name' => 'Acme Support Ltd',
            'support_phone' => '+381 11 555 0100',
            'website_url' => 'https://acme.test',
        ]);

        $agent = $this->agent();
        $agent->update(['first_name' => 'Alex', 'last_name' => 'Ninkovic']);

        $conversation = $this->conversationFor($agent);

        $canned = $this->asTenant($this->acme, fn () => CannedResponse::factory()->create([
            'body' => '{{agent.first_name}} {{agent.last_name}}, {{tenant.name}}'
                .' — {{tenant.support_phone}} — {{tenant.website}}',
        ]));

        // The whole point of the columns: a signature says how to reach the
        // company without the number being retyped into every template.
        $this->actingAs($agent)
            ->getJson($this->url("/api/conversations/{$conversation->id}/canned-responses/{$canned->id}"))
            ->assertOk()
            ->assertJsonPath(
                'data.body',
                'Alex Ninkovic, Acme Support Ltd — +381 11 555 0100 — https://acme.test'
            );
    }

    public function test_the_tenant_name_token_is_the_public_name(): void
    {
        $this->acme->update(['name' => 'Acme', 'legal_name' => null]);

        $agent = $this->agent();
        $conversation = $this->conversationFor($agent);

        $canned = $this->asTenant($this->acme, fn () => CannedResponse::factory()->create([
            'body' => '{{tenant.name}}',
        ]));

        // Falls back to the workspace name, so a tenant that never set a legal
        // name still signs off as something rather than as nothing.
        $this->actingAs($agent)
            ->getJson($this->url("/api/conversations/{$conversation->id}/canned-responses/{$canned->id}"))
            ->assertOk()
            ->assertJsonPath('data.body', 'Acme');
    }

    public function test_an_unpublished_detail_renders_as_nothing_rather_than_braces(): void
    {
        $agent = $this->agent();
        $conversation = $this->conversationFor($agent);

        $canned = $this->asTenant($this->acme, fn () => CannedResponse::factory()->create([
            'body' => 'Call us on {{tenant.support_phone}}.',
        ]));

        // A tenant that has published no number is ordinary. The template
        // author referencing one anyway gets a gap they can see in the
        // preview, which is the same deal every other token offers.
        $this->actingAs($agent)
            ->getJson($this->url("/api/conversations/{$conversation->id}/canned-responses/{$canned->id}"))
            ->assertOk()
            ->assertJsonPath('data.body', 'Call us on .');
    }

    public function test_no_token_exposes_an_agents_phone_number(): void
    {
        $agent = $this->agent();
        $agent->update(['phone' => '+381 60 123 4567']);

        $conversation = $this->conversationFor($agent);

        // users.phone is for colleagues reaching each other. These templates
        // are rendered into mail a customer reads, so the whitelist is where
        // that intent is enforced — this asserts nobody adds the token later
        // "for completeness". Both halves are checked: that no such token is
        // advertised, and that writing one by hand fills nothing.
        $advertised = $this->actingAs($agent)
            ->getJson($this->url('/api/canned-responses/placeholders'))
            ->assertOk()
            ->json('data');

        // Scoped to people, not to the word: tenant.support_phone is a token
        // on purpose. The rule is that a *person's* number is never one — the
        // company's published number is the whole reason the other exists.
        foreach ($advertised as $token) {
            $this->assertDoesNotMatchRegularExpression('/^(agent|contact)\..*phone/', $token);
        }

        $canned = $this->asTenant($this->acme, fn () => CannedResponse::factory()->create([
            'body' => 'Call me on {{agent.phone}}.',
        ]));

        $this->actingAs($agent)
            ->getJson($this->url("/api/conversations/{$conversation->id}/canned-responses/{$canned->id}"))
            ->assertOk()
            ->assertJsonPath('data.body', 'Call me on .');
    }

    public function test_another_tenants_responses_are_never_listed(): void
    {
        $globex = Tenant::factory()->create(['slug' => 'globex']);
        $this->asTenant($globex, fn () => CannedResponse::factory()->create(['name' => 'Globex wording']));

        $this->actingAs($this->agent())
            ->getJson($this->url('/api/canned-responses'))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }
}
