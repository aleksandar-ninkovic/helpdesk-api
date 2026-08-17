<?php

namespace Tests\Feature\Search;

use App\Actions\RecordMessage;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\Tenant;
use App\Models\User;
use App\Search\Contracts\ConversationSearch;
use App\Search\Noop\NoopMessageIndex;
use App\Search\SearchHit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * The endpoint and the indexing plumbing, with no cluster involved. What the
 * engine does with a query is covered against a real cluster in
 * OpenSearchIndexTest, which skips itself when there isn't one.
 */
class SearchEndpointTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    /** Makes search return exactly these conversations, in this order. */
    private function searchReturns(int ...$conversationIds): void
    {
        $hits = array_map(
            fn (int $id) => new SearchHit($id, $id * 100, "a match in {$id}", 1.0),
            $conversationIds,
        );

        $this->app->bind(ConversationSearch::class, fn () => new class($hits) implements ConversationSearch
        {
            public function __construct(private array $hits) {}

            public function search(string $query, int $limit = 25): array
            {
                return $this->hits;
            }
        });
    }

    public function test_recording_a_message_indexes_it(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);

        $message = $this->asTenant($tenant, function () {
            $conversation = Conversation::factory()->create();

            return app(RecordMessage::class)(
                conversation: $conversation,
                author: Contact::factory()->create(),
                body: 'the printer jams on duplex',
            );
        });

        $this->assertContains(
            $message->id,
            $this->app->make(NoopMessageIndex::class)->indexed,
            'the index must be kept in step by the listener, not by a nightly job'
        );
    }

    public function test_a_query_is_required(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);
        $user = $this->asTenant($tenant, fn () => User::factory()->admin()->create());

        $this->actingAs($user)
            ->getJson($this->urlFor($tenant, '/api/conversations/search'))
            ->assertStatus(422);

        // Single characters match far too much to be worth the round trip.
        $this->actingAs($user)
            ->getJson($this->urlFor($tenant, '/api/conversations/search?q=a'))
            ->assertStatus(422);
    }

    public function test_results_an_agent_may_not_see_are_dropped(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);

        [$agent, $mine, $theirs] = $this->asTenant($tenant, function () {
            $support = Inbox::factory()->create(['name' => 'Support']);
            $billing = Inbox::factory()->create(['name' => 'Billing']);

            $agent = User::factory()->create();
            $agent->inboxes()->attach($support);

            return [
                $agent,
                Conversation::factory()->inInbox($support)->create(),
                Conversation::factory()->inInbox($billing)->create(),
            ];
        });

        // The index offers both. Authorization is the database's job, and it
        // has to hold even when the index is wrong or stale.
        $this->searchReturns($theirs->id, $mine->id);

        $response = $this->actingAs($agent)
            ->getJson($this->urlFor($tenant, '/api/conversations/search?q=printer'))
            ->assertOk();

        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $mine->id);
    }

    public function test_relevance_order_from_the_index_is_preserved(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);

        [$admin, $first, $second, $third] = $this->asTenant($tenant, fn () => [
            User::factory()->admin()->create(),
            Conversation::factory()->create(),
            Conversation::factory()->create(),
            Conversation::factory()->create(),
        ]);

        // Deliberately not ascending by id: the database returns rows in its
        // own order, so ranking has to survive the round trip through it.
        $this->searchReturns($third->id, $first->id, $second->id);

        $response = $this->actingAs($admin)
            ->getJson($this->urlFor($tenant, '/api/conversations/search?q=printer'))
            ->assertOk();

        $response->assertJsonPath('data.0.id', $third->id);
        $response->assertJsonPath('data.1.id', $first->id);
        $response->assertJsonPath('data.2.id', $second->id);
    }

    public function test_a_hit_naming_a_conversation_that_no_longer_exists_is_ignored(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);
        $admin = $this->asTenant($tenant, fn () => User::factory()->admin()->create());

        // The index is eventually consistent, so it will sometimes name rows
        // that have since gone. That must be uneventful, not an error.
        $this->searchReturns(999_999);

        $this->actingAs($admin)
            ->getJson($this->urlFor($tenant, '/api/conversations/search?q=printer'))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_the_snippet_is_returned_with_the_conversation(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);

        [$admin, $conversation] = $this->asTenant($tenant, fn () => [
            User::factory()->admin()->create(),
            Conversation::factory()->create(),
        ]);

        $this->searchReturns($conversation->id);

        $this->actingAs($admin)
            ->getJson($this->urlFor($tenant, '/api/conversations/search?q=printer'))
            ->assertOk()
            ->assertJsonPath('data.0.search_snippet', "a match in {$conversation->id}");
    }
}
