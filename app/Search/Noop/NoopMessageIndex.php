<?php

namespace App\Search\Noop;

use App\Models\Message;
use App\Search\Contracts\ConversationSearch;
use App\Search\Contracts\MessageIndexer;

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

    public function search(string $query, int $limit = 25): array
    {
        return [];
    }

    public function index(Message $message): void
    {
        $this->indexed[] = (int) $message->getKey();
    }

    public function indexMany(iterable $messages): void
    {
        foreach ($messages as $message) {
            $this->index($message);
        }
    }

    public function remove(int $messageId): void
    {
        $this->removed[] = $messageId;
    }

    public function ensureIndex(): void {}

    public function deleteIndex(): void {}

    public function refresh(): void {}
}
