<?php

namespace App\Search\Contracts;

use App\Models\Message;

/**
 * The write side of search.
 *
 * Everything the index holds is derived from rows that already exist in
 * MariaDB, which is what makes the index disposable: it can be deleted and
 * rebuilt from the source at any time. Nothing may ever be written here that
 * isn't recoverable that way — the moment the index holds the only copy of
 * something, an indexing bug becomes data loss rather than a rebuild.
 */
interface MessageIndexer
{
    /** Adds or replaces one message's document. Safe to repeat. */
    public function index(Message $message): void;

    /**
     * @param  iterable<Message>  $messages
     */
    public function indexMany(iterable $messages): void;

    /**
     * Drops one message's document.
     *
     * Takes an id rather than a model, because the usual caller is deleting
     * or redacting the row and may no longer have one to hand.
     */
    public function remove(int $messageId): void;

    /** Creates the index and its mapping if they don't exist yet. */
    public function ensureIndex(): void;

    /** Drops the index entirely, for a rebuild from source. */
    public function deleteIndex(): void;

    /**
     * Makes pending writes visible to search.
     *
     * Search is near-real-time — a write becomes searchable after a refresh,
     * which happens on its own schedule. Production should never call this;
     * tests and reindexing need it so they aren't asserting against an index
     * that hasn't caught up.
     */
    public function refresh(): void;
}
