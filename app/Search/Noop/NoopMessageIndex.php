<?php

namespace App\Search\Noop;

use App\Models\Message;
use App\Search\Contracts\ConversationSearch;
use App\Search\Contracts\MessageIndexer;
use App\Search\SearchHit;

/**
 * Accepts every write and finds nothing.
 *
 * What the test suite runs on, so 150-odd tests that have nothing to do with
 * search don't require a cluster to be up. The tests that are about search
 * either use this to assert the plumbing, or talk to a real cluster and skip
 * themselves when there isn't one.
 */
class NoopMessageIndex implements ConversationSearch, MessageIndexer
{
    /** @var list<int> */
    public array $indexed = [];

    /** @var list<int> */
    public array $removed = [];

    /**
     * Always empty. A test asserting on results wants a real cluster; one
     * asserting on plumbing wants this.
     *
     * @return list<SearchHit>
     */
    public function search(string $query, int $limit = 25): array
    {
        return [];
    }

    /** Records the id in $indexed so a test can assert what would have been written. */
    public function index(Message $message): void
    {
        $this->indexed[] = (int) $message->getKey();
    }

    /**
     * @param  iterable<Message>  $messages
     */
    public function indexMany(iterable $messages): void
    {
        foreach ($messages as $message) {
            $this->index($message);
        }
    }

    /** Records the id in $removed rather than deleting anything. */
    public function remove(int $messageId): void
    {
        $this->removed[] = $messageId;
    }

    /** Nothing to create. */
    public function ensureIndex(): void {}

    /** Nothing to drop. */
    public function deleteIndex(): void {}

    /** Nothing is pending, so there is nothing to make visible. */
    public function refresh(): void {}
}
