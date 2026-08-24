<?php

namespace App\Listeners;

use App\Events\MessageRecorded;
use App\Models\Message;
use App\Search\Contracts\MessageIndexer;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * The fourth subscriber to MessageRecorded, and the one that keeps the search
 * index in step with the database.
 *
 * Queued, because indexing must never be able to fail a reply. A message that
 * saved but didn't index is a search result missing until the next reindex;
 * a message that failed to save because search was down is lost work and an
 * agent staring at an error.
 *
 * Unlike SendOutboundReply, this indexes every message regardless of
 * visibility or author: agents search their own replies and their internal
 * notes, and often that's exactly what they're looking for. Visibility is
 * stored on the document so a future contact-facing search can exclude notes
 * without needing a second index.
 */
class IndexMessage implements ShouldQueue
{
    /** @param  MessageIndexer  $index  the port; which adapter is bound is a config choice */
    public function __construct(private MessageIndexer $indexer) {}

    /**
     * Adds the new message to the search index.
     *
     * Re-reads the message rather than trusting the event, which carries ids
     * only. Runs inside the tenant context QueueTenancy restores.
     */
    public function handle(MessageRecorded $event): void
    {
        $message = Message::with('conversation')->find($event->messageId);

        // Recorded and then deleted before the job ran. Nothing to index, and
        // nothing wrong either.
        if ($message === null) {
            return;
        }

        $this->indexer->index($message);
    }
}
