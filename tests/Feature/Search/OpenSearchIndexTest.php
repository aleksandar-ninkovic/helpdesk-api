<?php

namespace Tests\Feature\Search;

use App\Messages\QuotedText;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\Message;
use App\Models\Tenant;
use App\Search\OpenSearch\OpenSearchMessageIndex;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use OpenSearch\GuzzleClientFactory;
use RuntimeException;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Against a real cluster, because the interesting behaviour here belongs to
 * the engine — the tenant filter, field collapsing, what the analyzer matches
 * — and a fake asserting on our own query array would only prove we built the
 * array we meant to build, not that it does anything.
 *
 * Skips itself when no cluster is reachable, so the suite still runs anywhere.
 * Uses its own index, so a test can never touch development data; the whole
 * reason this test exists in this shape is that an earlier version did.
 */
class OpenSearchIndexTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private const INDEX = 'helpdesk-messages-testing';

    private OpenSearchMessageIndex $index;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $client = (new GuzzleClientFactory)->create([
            'base_uri' => config('search.host'),
        ]);

        try {
            $client->info();
        } catch (\Throwable $e) {
            $this->markTestSkipped('No OpenSearch cluster reachable: '.$e->getMessage());
        }

        $this->index = new OpenSearchMessageIndex(
            client: $client,
            tenants: app(TenantContext::class),
            quoted: new QuotedText,
            index: self::INDEX,
        );

        $this->index->deleteIndex();
        $this->index->ensureIndex();
    }

    protected function tearDown(): void
    {
        if (isset($this->index)) {
            $this->index->deleteIndex();
        }

        parent::tearDown();
    }

    private function messageIn(Tenant $tenant, string $body, ?string $subject = null): Message
    {
        return $this->asTenant($tenant, function () use ($body, $subject) {
            $inbox = Inbox::factory()->create();
            $contact = Contact::factory()->create();
            $conversation = Conversation::factory()
                ->inInbox($inbox)
                ->from($contact)
                ->create($subject === null ? [] : ['subject' => $subject]);

            return Message::factory()
                ->inConversation($conversation)
                ->fromContact($contact)
                ->create(['body_text' => $body]);
        });
    }

    public function test_a_message_can_be_found_by_its_text(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $message = $this->messageIn($acme, 'The printer jams whenever I print duplex.');

        $this->index->index($message);
        $this->index->refresh();

        $hits = $this->asTenant($acme, fn () => $this->index->search('duplex'));

        $this->assertCount(1, $hits);
        $this->assertSame($message->conversation_id, $hits[0]->conversationId);
        $this->assertStringContainsString('duplex', (string) $hits[0]->snippet);
    }

    public function test_another_tenants_message_is_never_returned(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        $this->index->index($this->messageIn($globex, 'The printer jams whenever I print duplex.'));
        $this->index->refresh();

        // Same words, different tenant. Nothing about the query says which
        // tenant it is for except the context the adapter reads itself.
        $hits = $this->asTenant($acme, fn () => $this->index->search('duplex'));

        $this->assertSame([], $hits);
    }

    public function test_searching_without_a_tenant_is_refused(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $this->index->index($this->messageIn($acme, 'The printer jams on duplex.'));
        $this->index->refresh();

        // TenantScope deliberately fails open so operator tooling can read
        // across tenants. Search has no such use, and failing open here would
        // return every tenant's conversations to whoever asked.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Refusing to search without a resolved tenant');

        $this->index->search('duplex');
    }

    public function test_quoted_text_is_not_indexed(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);

        $message = $this->messageIn($acme, implode("\n", [
            'Thanks, that sorted it.',
            '',
            '> The printer jams whenever you print duplex.',
        ]));

        $this->index->index($message);
        $this->index->refresh();

        // Indexing the quote would make this reply match "duplex" as strongly
        // as the message that actually reported the problem, and every later
        // reply in the thread would match it too.
        $this->assertSame([], $this->asTenant($acme, fn () => $this->index->search('duplex')));
        $this->assertCount(1, $this->asTenant($acme, fn () => $this->index->search('sorted')));
    }

    public function test_a_long_thread_returns_one_hit_not_one_per_message(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $first = $this->messageIn($acme, 'The printer jams on duplex.');

        $extra = $this->asTenant($acme, fn () => Message::factory()
            ->count(3)
            ->inConversation($first->conversation)
            ->create(['body_text' => 'Still jamming on duplex.']));

        $this->index->indexMany([$first, ...$extra]);
        $this->index->refresh();

        // Without collapsing, one busy conversation fills the page with itself.
        $hits = $this->asTenant($acme, fn () => $this->index->search('duplex'));

        $this->assertCount(1, $hits);
        $this->assertSame($first->conversation_id, $hits[0]->conversationId);
    }

    public function test_the_subject_is_searchable(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $message = $this->messageIn($acme, 'It happens every time.', 'Duplex printing fails');

        $this->index->index($message);
        $this->index->refresh();

        $this->assertCount(1, $this->asTenant($acme, fn () => $this->index->search('duplex')));
    }

    public function test_a_snippet_marks_the_match_without_passing_markup_through(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);

        // The highlighter wraps matches but leaves everything around them
        // exactly as the sender wrote it, so an unescaped snippet rendered as
        // HTML would run this.
        $message = $this->messageIn(
            $acme,
            'The printer <script>alert(1)</script> jams on duplex.',
        );

        $this->index->index($message);
        $this->index->refresh();

        $snippet = (string) $this->asTenant($acme, fn () => $this->index->search('duplex'))[0]->snippet;

        $this->assertStringContainsString('<mark>duplex</mark>', $snippet);
        $this->assertStringNotContainsString('<script>', $snippet);
        $this->assertStringContainsString('&lt;script&gt;', $snippet);
    }

    public function test_a_removed_message_stops_matching(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $message = $this->messageIn($acme, 'The printer jams on duplex.');

        $this->index->index($message);
        $this->index->refresh();
        $this->assertCount(1, $this->asTenant($acme, fn () => $this->index->search('duplex')));

        $this->index->remove($message->id);
        $this->index->refresh();

        $this->assertSame([], $this->asTenant($acme, fn () => $this->index->search('duplex')));
    }
}
