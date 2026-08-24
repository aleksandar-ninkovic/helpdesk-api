<?php

namespace App\Listeners;

use App\Events\MessageRecorded;
use App\Models\Conversation;
use App\Models\ConversationActivity;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Appends to a conversation's trail.
 *
 * The second subscriber to MessageRecorded, and it exists partly to be that:
 * the notification listener knows nothing about it, this knows nothing about
 * the notification listener, and the action that dispatched the event knows
 * about neither. That's the property a broker is for — adding search indexing
 * later means adding a class, not editing a publisher.
 *
 * Queued, so tenant_id comes from the context QueueTenancy restores rather
 * than being set here.
 */
class RecordConversationActivity implements ShouldQueue
{
    /** Appends a `message_recorded` entry to the conversation's activity trail. */
    public function handle(MessageRecorded $event): void
    {
        // The conversation can legitimately be gone by the time this runs —
        // deleted between dispatch and processing. There's nothing to record
        // then, and failing the job would only add noise. This is not a guard
        // against dispatching mid-transaction; the queue's after_commit
        // setting is what handles that.
        if (! Conversation::whereKey($event->conversationId)->exists()) {
            return;
        }

        $activity = ConversationActivity::make([
            'conversation_id' => $event->conversationId,
            'type' => ConversationActivity::TYPE_MESSAGE_RECORDED,
            'meta' => [
                'message_id' => $event->messageId,
                'visibility' => $event->visibility->value,
            ],
        ]);

        // Set through the morph map aliases the event already carries, rather
        // than resolving the author model just to associate it.
        $activity->actor_type = $event->authorType;
        $activity->actor_id = $event->authorId;

        $activity->save();
    }
}
