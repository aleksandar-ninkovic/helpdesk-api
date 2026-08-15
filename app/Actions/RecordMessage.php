<?php

namespace App\Actions;

use App\Enums\MessageVisibility;
use App\Events\MessageRecorded;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;

/**
 * The one way a message enters a conversation: writes it, then announces it.
 *
 * Deliberately not a model event on Message::created. Seeding creates messages
 * too, and seeding a demo tenant must not send anyone mail — so the announcement
 * belongs to the application layer, where the callers are the ones that
 * represent something actually happening. Moving this into the model would look
 * tidier and would start emailing people during `migrate:fresh --seed`.
 *
 * Mail ingestion will call this too, which is the point of it being an object
 * rather than a private method on a controller.
 */
class RecordMessage
{
    public function __invoke(
        Conversation $conversation,
        Contact|User $author,
        string $body,
        MessageVisibility $visibility = MessageVisibility::Public,
        ?array $channelMetadata = null,
    ): Message {
        $message = Message::make([
            'body_text' => $body,
            'visibility' => $visibility,
            'channel_metadata' => $channelMetadata,
        ]);

        $message->conversation()->associate($conversation);
        $message->author()->associate($author);
        $message->save();

        MessageRecorded::dispatch(
            $conversation->tenant_id,
            $conversation->id,
            $message->id,
            $conversation->inbox_id,
            $conversation->assignee_id,
            $message->getRawOriginal('author_type'),
            $message->author_id,
            $visibility,
        );

        return $message;
    }
}
