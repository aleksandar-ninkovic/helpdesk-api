<?php

namespace App\Search\OpenSearch;

use App\Messages\QuotedText;
use App\Models\Message;
use App\Search\Contracts\ConversationSearch;
use App\Search\Contracts\MessageIndexer;
use App\Search\SearchHit;
use App\Tenancy\TenantContext;
use OpenSearch\Client;
use OpenSearch\Exception\NotFoundHttpException;
use RuntimeException;

/**
 * The only class that knows OpenSearch exists.
 *
 * Reads and writes live together because they share one index and one mapping;
 * splitting them would duplicate that knowledge without separating anything
 * real. The two interfaces it implements are what callers depend on, and they
 * are separate, so a later move to a standalone service can split the classes
 * without touching a single call site.
 */
class OpenSearchMessageIndex implements ConversationSearch, MessageIndexer
{
    /**
     * Markers the highlighter puts around matches. Chosen so they cannot
     * occur in a message body and cannot survive HTML escaping unchanged,
     * which is what lets snippet() tell them apart from the sender's own text.
     */
    private const HIGHLIGHT_OPEN = '{{hl}}';

    private const HIGHLIGHT_CLOSE = '{{/hl}}';

    /**
     * @param  TenantContext  $tenants  read on every call rather than captured,
     *                                  so isolation follows the request
     * @param  string  $index  one index for all tenants, filtered per query
     */
    public function __construct(
        private Client $client,
        private TenantContext $tenants,
        private QuotedText $quoted,
        private string $index,
    ) {}

    /**
     * Full-text search across this tenant's messages.
     *
     * Returns ids and highlights only; the caller re-reads the conversations
     * from MariaDB and re-checks authorization there, because the index is
     * derived data and is never the authority on who may see what.
     *
     * @return list<SearchHit> ranked best first, empty for a blank query
     */
    public function search(string $query, int $limit = 25): array
    {
        $query = trim($query);

        if ($query === '') {
            return [];
        }

        $response = $this->client->search([
            'index' => $this->index,
            'body' => [
                'size' => $limit,
                'query' => [
                    'bool' => [
                        'must' => [[
                            'multi_match' => [
                                'query' => $query,
                                // Subject is weighted above body: a thread
                                // about billing is a better answer to
                                // "billing" than one that mentions it once in
                                // passing.
                                'fields' => ['subject^3', 'body'],
                                // Tolerates a typo in longer words without
                                // matching everything, which is where support
                                // search is usually failed by exact matching.
                                'fuzziness' => 'AUTO',
                            ],
                        ]],
                        'filter' => [$this->tenantFilter()],
                    ],
                ],
                // One hit per conversation, the best-scoring message in it.
                // Without this a long thread floods the results with itself.
                'collapse' => ['field' => 'conversation_id'],
                'highlight' => [
                    'fields' => ['body' => (object) []],
                    'fragment_size' => 160,
                    'number_of_fragments' => 1,
                    // Sentinels rather than real tags. The highlighter wraps
                    // matches but does not escape the text around them, so a
                    // snippet returned with <em> in it would carry whatever
                    // markup the sender wrote straight through. See snippet().
                    'pre_tags' => [self::HIGHLIGHT_OPEN],
                    'post_tags' => [self::HIGHLIGHT_CLOSE],
                ],
            ],
        ]);

        return array_map(
            fn (array $hit) => new SearchHit(
                conversationId: (int) $hit['_source']['conversation_id'],
                messageId: (int) $hit['_source']['message_id'],
                snippet: $this->snippet($hit['highlight']['body'][0] ?? null),
                score: (float) ($hit['_score'] ?? 0),
            ),
            $response['hits']['hits'] ?? [],
        );
    }

    /** Writes one message's document, replacing any existing one with that id. */
    public function index(Message $message): void
    {
        $this->client->index([
            'index' => $this->index,
            'id' => (string) $message->getKey(),
            'body' => $this->document($message),
        ]);
    }

    /**
     * Writes many documents in one bulk request, for reindexing from source.
     *
     * @param  iterable<Message>  $messages
     *
     * @throws RuntimeException when the bulk response reports per-item
     *                          failures, which arrive inside an HTTP 200
     */
    public function indexMany(iterable $messages): void
    {
        $body = [];

        foreach ($messages as $message) {
            $body[] = ['index' => ['_index' => $this->index, '_id' => (string) $message->getKey()]];
            $body[] = $this->document($message);
        }

        if ($body === []) {
            return;
        }

        $response = $this->client->bulk(['body' => $body]);

        // Bulk reports per-item failures in a 200 response, so a bulk call
        // that "succeeded" can have written nothing. Silence here would mean
        // a reindex that reports success and leaves gaps.
        if (($response['errors'] ?? false) === true) {
            $first = collect($response['items'] ?? [])
                ->pluck('index.error.reason')
                ->filter()
                ->first();

            throw new RuntimeException('Bulk indexing failed: '.($first ?? 'unknown error'));
        }
    }

    /** Deletes one document, treating an already-missing one as success. */
    public function remove(int $messageId): void
    {
        $this->ignoringMissing(fn () => $this->client->delete([
            'index' => $this->index,
            'id' => (string) $messageId,
        ]));
    }

    /**
     * Creates the index and its mapping if absent, and does nothing if not.
     *
     * The mapping matters: it is what makes tenant_id a filterable keyword
     * and the body analysed text, so an index created implicitly by a write
     * would search differently from one created here.
     */
    public function ensureIndex(): void
    {
        if ($this->client->indices()->exists(['index' => $this->index])) {
            return;
        }

        $this->client->indices()->create([
            'index' => $this->index,
            'body' => [
                'settings' => [
                    // Single node, so a replica would never be allocated and
                    // the cluster would sit yellow forever.
                    'number_of_shards' => 1,
                    'number_of_replicas' => 0,
                ],
                'mappings' => [
                    // Strict: an unmapped field is a mistake, and dynamic
                    // mapping would quietly guess a type from whichever
                    // document happened to arrive first.
                    'dynamic' => 'strict',
                    'properties' => [
                        'tenant_id' => ['type' => 'long'],
                        'conversation_id' => ['type' => 'long'],
                        'message_id' => ['type' => 'long'],
                        'inbox_id' => ['type' => 'long'],
                        'visibility' => ['type' => 'keyword'],
                        'author_kind' => ['type' => 'keyword'],
                        'subject' => ['type' => 'text'],
                        'body' => ['type' => 'text'],
                        'created_at' => ['type' => 'date'],
                    ],
                ],
            ],
        ]);
    }

    /** Drops the whole index. Safe to call when it does not exist. */
    public function deleteIndex(): void
    {
        $this->ignoringMissing(fn () => $this->client->indices()->delete([
            'index' => $this->index,
        ]));
    }

    /**
     * Forces pending writes to become searchable.
     *
     * For tests and reindexing only — production relies on the cluster's own
     * refresh interval, and calling this per write would cost far more than
     * near-real-time search is worth.
     */
    public function refresh(): void
    {
        $this->ignoringMissing(fn () => $this->client->indices()->refresh([
            'index' => $this->index,
        ]));
    }

    /**
     * Runs a call that is allowed to find nothing.
     *
     * Deleting an index that isn't there, or a document already gone, is the
     * desired end state rather than a failure. The client raises a typed 404
     * for these; the older `['client' => ['ignore' => [404]]]` option belongs
     * to the deprecated transport and is silently ignored by this one.
     */
    private function ignoringMissing(callable $call): void
    {
        try {
            $call();
        } catch (NotFoundHttpException) {
            // Nothing to do.
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function document(Message $message): array
    {
        $conversation = $message->conversation;

        return [
            // Taken from the row, not from the current context: reindexing
            // walks every tenant's messages at once, and a document stamped
            // with whatever happened to be resolved at the time would be
            // catastrophic here in a way it never is for an Eloquent write.
            'tenant_id' => (int) $message->tenant_id,
            'conversation_id' => (int) $message->conversation_id,
            'message_id' => (int) $message->getKey(),
            'inbox_id' => (int) $conversation->inbox_id,
            'visibility' => $message->visibility->value,
            'author_kind' => $message->getRawOriginal('author_type'),
            'subject' => $conversation->subject,
            // Only what someone wrote. Indexing the quoted thread underneath
            // would make every reply match every term in the conversation,
            // and a long thread would rank above the message that actually
            // answers the query.
            'body' => $this->quoted->split((string) $message->body_text)['visible'],
            'created_at' => $message->created_at?->toIso8601String(),
        ];
    }

    /**
     * Turns a highlighted fragment into markup that is safe to render.
     *
     * Everything is escaped first, including anything the sender wrote, and
     * only then are the sentinels — which escaping leaves untouched — swapped
     * for real tags. Doing it in this order is the whole point: escaping after
     * inserting the tags would destroy them, and inserting them after escaping
     * anything else would let a crafted message body through.
     *
     * Done here rather than in the view so that no consumer, including a
     * future one on the other side of an HTTP call, has to remember.
     */
    private function snippet(?string $fragment): ?string
    {
        if ($fragment === null) {
            return null;
        }

        $escaped = htmlspecialchars($fragment, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return str_replace(
            [self::HIGHLIGHT_OPEN, self::HIGHLIGHT_CLOSE],
            ['<mark>', '</mark>'],
            $escaped,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function tenantFilter(): array
    {
        $tenantId = $this->tenants->id();

        // Fails closed, unlike TenantScope, which deliberately doesn't filter
        // when no tenant is resolved so that operator tooling can read across
        // tenants. There is no such use for search, and the same open failure
        // here would mean one tenant's query silently returning another's
        // conversations. An unscoped search is a bug, so it throws.
        if ($tenantId === null) {
            throw new RuntimeException('Refusing to search without a resolved tenant.');
        }

        return ['term' => ['tenant_id' => $tenantId]];
    }
}
