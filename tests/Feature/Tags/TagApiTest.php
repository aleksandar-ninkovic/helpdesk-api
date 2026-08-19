<?php

namespace Tests\Feature\Tags;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\Tag;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class TagApiTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private Tenant $acme;

    protected function setUp(): void
    {
        parent::setUp();

        $this->acme = Tenant::factory()->create(['slug' => 'acme']);
    }

    private function admin(): User
    {
        return $this->asTenant($this->acme, fn () => User::factory()->admin()->create());
    }

    private function url(string $path): string
    {
        return $this->urlFor($this->acme, $path);
    }

    /** A conversation the agent may actually touch. */
    private function conversationFor(User $agent): Conversation
    {
        return $this->asTenant($this->acme, function () use ($agent) {
            $inbox = Inbox::factory()->create();
            $agent->inboxes()->attach($inbox);

            return Conversation::factory()->inInbox($inbox)->create();
        });
    }

    public function test_applying_a_new_tag_creates_it(): void
    {
        $admin = $this->admin();
        $conversation = $this->conversationFor($admin);

        // One request for "apply this tag", whether or not it already exists.
        // Branching in the client means every caller has to branch the same
        // way.
        $this->actingAs($admin)
            ->postJson($this->url("/api/conversations/{$conversation->id}/tags"), ['name' => 'Billing'])
            ->assertOk()
            ->assertJsonPath('data.0.name', 'billing');

        $this->assertSame(1, $this->asTenant($this->acme, fn () => Tag::count()));
    }

    public function test_applying_an_existing_tag_under_another_casing_reuses_it(): void
    {
        $admin = $this->admin();
        $conversation = $this->conversationFor($admin);

        $this->asTenant($this->acme, fn () => Tag::factory()->create(['name' => 'billing']));

        $this->actingAs($admin)
            ->postJson($this->url("/api/conversations/{$conversation->id}/tags"), ['name' => ' BILLING '])
            ->assertOk();

        // Normalising before the lookup is what stops this creating a second
        // tag and hitting the unique index.
        $this->assertSame(1, $this->asTenant($this->acme, fn () => Tag::count()));
    }

    public function test_applying_a_tag_twice_is_a_no_op(): void
    {
        $admin = $this->admin();
        $conversation = $this->conversationFor($admin);

        $this->actingAs($admin)
            ->postJson($this->url("/api/conversations/{$conversation->id}/tags"), ['name' => 'billing'])
            ->assertOk();

        // Agents will do this: the tag is in the list either way, so it has to
        // be uneventful rather than a duplicate-key error.
        $this->actingAs($admin)
            ->postJson($this->url("/api/conversations/{$conversation->id}/tags"), ['name' => 'billing'])
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_a_contact_takes_tags_from_the_same_vocabulary(): void
    {
        $admin = $this->admin();
        $conversation = $this->conversationFor($admin);
        $contact = $this->asTenant($this->acme, fn () => Contact::factory()->create());

        $this->actingAs($admin)
            ->postJson($this->url("/api/conversations/{$conversation->id}/tags"), ['name' => 'enterprise'])
            ->assertOk();

        $this->actingAs($admin)
            ->postJson($this->url("/api/contacts/{$contact->id}/tags"), ['name' => 'enterprise'])
            ->assertOk();

        // One vocabulary, two kinds of thing carrying it.
        $this->assertSame(1, $this->asTenant($this->acme, fn () => Tag::count()));
    }

    public function test_removing_a_tag_leaves_the_tag_itself(): void
    {
        $admin = $this->admin();
        $conversation = $this->conversationFor($admin);

        $this->actingAs($admin)
            ->postJson($this->url("/api/conversations/{$conversation->id}/tags"), ['name' => 'billing'])
            ->assertOk();

        $tag = $this->asTenant($this->acme, fn () => Tag::sole());

        $this->actingAs($admin)
            ->deleteJson($this->url("/api/conversations/{$conversation->id}/tags/{$tag->id}"))
            ->assertNoContent();

        // Deleting the vocabulary entry because one agent changed their mind
        // about one conversation would be a surprising amount of collateral.
        $this->assertSame(1, $this->asTenant($this->acme, fn () => Tag::count()));
    }

    public function test_an_agent_outside_the_inbox_cannot_tag_the_conversation(): void
    {
        $outsider = $this->asTenant($this->acme, fn () => User::factory()->create());
        $conversation = $this->conversationFor($this->admin());

        $this->actingAs($outsider)
            ->postJson($this->url("/api/conversations/{$conversation->id}/tags"), ['name' => 'billing'])
            ->assertForbidden();
    }

    public function test_the_listing_carries_usage_counts_most_used_first(): void
    {
        $admin = $this->admin();

        $this->asTenant($this->acme, function () {
            $used = Tag::factory()->create(['name' => 'billing']);
            $stray = Tag::factory()->create(['name' => 'biling']);

            Conversation::factory()->count(2)->create()->each(fn ($c) => $c->tags()->attach($used));
            Conversation::factory()->create()->tags()->attach($stray);
        });

        $response = $this->actingAs($admin)->getJson($this->url('/api/tags'))->assertOk();

        $response->assertJsonPath('data.0.name', 'billing');
        $response->assertJsonPath('data.0.usage_count', 2);
        // The tail is where the duplicates live, so it has to be visible.
        $response->assertJsonPath('data.1.name', 'biling');
        $response->assertJsonPath('data.1.usage_count', 1);
    }

    public function test_creating_a_duplicate_is_a_validation_failure_not_a_crash(): void
    {
        $admin = $this->admin();
        $this->asTenant($this->acme, fn () => Tag::factory()->create(['name' => 'billing']));

        // Normalised before the uniqueness rule runs, or "Billing" would pass
        // validation and then hit the index — a 500 where a 422 belongs.
        $this->actingAs($admin)
            ->postJson($this->url('/api/tags'), ['name' => 'Billing'])
            ->assertStatus(422);
    }

    public function test_an_agent_may_create_but_not_rename_or_delete(): void
    {
        $agent = $this->asTenant($this->acme, fn () => User::factory()->create());
        $tag = $this->asTenant($this->acme, fn () => Tag::factory()->create());

        // Creating is additive and reversible; the worst case is a duplicate
        // and merge exists for that.
        $this->actingAs($agent)->postJson($this->url('/api/tags'), ['name' => 'new one'])->assertCreated();

        // Renaming changes what every colleague already applied.
        $this->actingAs($agent)
            ->patchJson($this->url("/api/tags/{$tag->id}"), ['name' => 'renamed'])
            ->assertForbidden();

        $this->actingAs($agent)->deleteJson($this->url("/api/tags/{$tag->id}"))->assertForbidden();
    }

    public function test_an_admin_merges_one_tag_into_another(): void
    {
        $admin = $this->admin();

        [$loser, $winner, $conversation] = $this->asTenant($this->acme, function () {
            $loser = Tag::factory()->create(['name' => 'refund-request']);
            $winner = Tag::factory()->create(['name' => 'refund']);
            $conversation = Conversation::factory()->create();
            $conversation->tags()->attach($loser);

            return [$loser, $winner, $conversation];
        });

        $this->actingAs($admin)
            ->postJson($this->url("/api/tags/{$loser->id}/merge"), ['into' => $winner->id])
            ->assertOk()
            ->assertJsonPath('data.name', 'refund')
            ->assertJsonPath('data.usage_count', 1);

        $this->assertSame(['refund'], $conversation->fresh()->tags->pluck('name')->all());
        $this->assertNull($this->asTenant($this->acme, fn () => Tag::find($loser->id)));
    }

    public function test_a_tag_cannot_be_merged_into_itself_through_the_api(): void
    {
        $admin = $this->admin();
        $tag = $this->asTenant($this->acme, fn () => Tag::factory()->create());

        $this->actingAs($admin)
            ->postJson($this->url("/api/tags/{$tag->id}/merge"), ['into' => $tag->id])
            ->assertStatus(422);
    }

    public function test_another_tenants_tag_cannot_be_merged_into(): void
    {
        $globex = Tenant::factory()->create(['slug' => 'globex']);
        $foreign = $this->asTenant($globex, fn () => Tag::factory()->create(['name' => 'globex tag']));
        $mine = $this->asTenant($this->acme, fn () => Tag::factory()->create());

        // Merge deletes as it goes, so a foreign id has to fail validation
        // rather than get halfway.
        $this->actingAs($this->admin())
            ->postJson($this->url("/api/tags/{$mine->id}/merge"), ['into' => $foreign->id])
            ->assertStatus(422);

        $this->assertNotNull($this->asTenant($globex, fn () => Tag::find($foreign->id)));
    }

    public function test_another_tenants_tags_are_never_listed(): void
    {
        $globex = Tenant::factory()->create(['slug' => 'globex']);
        $this->asTenant($globex, fn () => Tag::factory()->create(['name' => 'globex only']));

        $this->actingAs($this->admin())
            ->getJson($this->url('/api/tags'))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }
}
