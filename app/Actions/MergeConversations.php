<?php

namespace App\Actions;

use App\Enums\AuditAction;
use App\Enums\ConversationStatus;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\Message;
use App\Search\Contracts\MessageIndexer;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Folds one conversation into another.
 *
 * The recovery mechanism the threading design depends on. Mail is threaded by
 * tagged reply address and header chain with no subject guessing, on the
 * grounds that a split thread is visible and fixable where a wrong merge is
 * not — and that argument only holds if fixing it is actually cheap. This is
 * the "cheap".
 *
 * An explicit agent action, never automatic. Appending an inbound message to
 * an existing conversation because the contact matches would be the same
 * irreversible guess the threader refuses to make, relocated.
 *
 * The loser is kept as a tombstone rather than deleted. Its tagged reply
 * address is already in a customer's mailbox, and a reply to it after the
 * merge has to land on the winner.
 */
class MergeConversations
{
    public function __construct(private readonly MessageIndexer $index) {}

    /**
     * @param  Conversation  $loser  folded away, and left pointing at the winner
     * @param  Conversation  $winner  keeps its id, and gains the loser's messages
     * @return Conversation the winner, reloaded
     *
     * @throws LogicException when asked to merge a conversation into itself,
     *                        or across inboxes
     */
    public function __invoke(Conversation $loser, Conversation $winner): Conversation
    {
        if ($loser->is($winner)) {
            throw new LogicException('A conversation cannot be merged into itself.');
        }

        // Different inboxes mean different audiences and, potentially,
        // different agents with access. Silently moving messages across that
        // boundary could show someone a thread they were never staffed on.
        if ($loser->inbox_id !== $winner->inbox_id) {
            throw new LogicException('Conversations in different inboxes cannot be merged.');
        }

        $movedIds = DB::transaction(function () use ($loser, $winner) {
            $ids = $loser->messages()->pluck('id')->all();

            // Attachments hang off messages, so they follow without being
            // touched. So does future threading: a reply quoting one of these
            // resolves through source_message_id to the message, and the
            // message now belongs to the winner.
            Message::query()->whereIn('id', $ids)->update(['conversation_id' => $winner->getKey()]);

            // Union rather than replace. Both sets were applied deliberately by
            // someone, and syncWithoutDetaching makes re-applying a tag the
            // winner already carries a no-op instead of a duplicate-key error.
            $winner->tags()->syncWithoutDetaching($loser->tags()->pluck('tags.id')->all());

            $loser->forceFill([
                'merged_into_id' => $winner->getKey(),
                // Nothing further will arrive here — anything that tries is
                // redirected — so leaving it open would keep a dead thread in
                // everyone's queue.
                'status' => ConversationStatus::Closed,
            ])->save();

            // Recomputed rather than compared: the loser's messages may be
            // older *or* newer, and the winner may now have none of its own.
            $winner->forceFill([
                'last_message_at' => $winner->messages()->max('created_at'),
            ])->save();

            return $ids;
        });

        // Outside the transaction: the index is derived, so a failure here is
        // repairable with search:reindex, and holding a database transaction
        // open across a network call to OpenSearch is not worth that.
        $this->index->indexMany(
            Message::query()->whereIn('id', $movedIds)->with('conversation')->cursor()
        );

        AuditLog::record(AuditAction::ConversationMerged, $winner, [
            'merged_id' => $loser->getKey(),
            'messages' => count($movedIds),
        ]);

        return $winner->refresh();
    }
}
