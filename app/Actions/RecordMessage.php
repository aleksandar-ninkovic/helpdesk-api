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
 * Deliberately not a model event on Message::created, for three reasons that
 * outlive local development:
 *
 *  - Test factories. Message::factory()->create() appears throughout the suite,
 *    and under a model event each one would dispatch jobs that the sync driver
 *    then actually runs — notifications sent during tests about something else.
 *  - The direction of the failure. Forgetting to call this means an event
 *    silently doesn't fire, which shows up in tests and does nothing in the
 *    world. A model hook plus suppression in factories and seeders fails the
 *    other way: forget to suppress and real mail reaches real people.
 *  - A row insert is not a domain event. Imports, backfills and corrections
 *    create rows without anything having been received — and mail ingestion
 *    will do exactly that, since a retried webhook must not re-notify everyone.
 *
 * Contrast with Message::booted(), which maintains last_message_at: that is an
 * invariant of the data, true on every write path, with no effect outside the
 * database. Model events for invariants, actions for announcements.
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
        /** The email Message-ID, when this came from mail. Threading keys on it. */
        ?string $sourceMessageId = null,
        ?string $bodyHtml = null,
        /**
         * Runs with the saved message, before the event goes out.
         *
         * Attachments have to exist by the time MessageRecorded is dispatched:
         * SendOutboundReply reads the message to build the email, and a reply
         * that left before its files were stored would arrive without them.
         * Doing it here rather than after the call makes that ordering a
         * property of this action instead of something every caller has to
         * remember — and independent of whether the queue happens to be
         * configured to hold dispatches until the transaction commits.
         */
        ?callable $then = null,
    ): Message {
        $message = Message::make([
            'body_text' => $body,
            'body_html' => $bodyHtml,
            'visibility' => $visibility,
            'channel_metadata' => $channelMetadata,
            'source_message_id' => $sourceMessageId,
        ]);

        $message->conversation()->associate($conversation);
        $message->author()->associate($author);
        $message->save();

        if ($then !== null) {
            $then($message);
        }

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
