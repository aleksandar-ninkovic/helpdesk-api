<?php

namespace App\Listeners;

use App\Enums\MessageVisibility;
use App\Events\MessageRecorded;
use App\Mail\ConversationReply;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Delivers an agent's reply to the contact.
 *
 * The third subscriber to MessageRecorded, alongside notifications and the
 * activity trail, and it needed nothing added to the publisher — the event
 * already carried both conditions this cares about. That's the fan-out
 * argument actually paying off rather than being asserted.
 *
 * Queued, so the tenant comes from the context QueueTenancy restores.
 */
class SendOutboundReply implements ShouldQueue
{
    /**
     * Sends an agent's public reply to the contact.
     *
     * Ignores internal notes and anything a contact wrote — the event fans out
     * to four subscribers, and deciding what is none of your business is each
     * subscriber's job.
     */
    public function handle(MessageRecorded $event): void
    {
        // Internal notes stay internal, and inbound mail must never be echoed
        // back at the person who sent it. Both fall out of the event's own
        // fields, which is why it carries them.
        if ($event->visibility !== MessageVisibility::Public || ! $event->authoredByAgent()) {
            return;
        }

        $conversation = Conversation::with(['inbox', 'contact'])->find($event->conversationId);
        // Eager-loaded because the Mailable turns them into mail parts.
        $message = Message::with('attachments')->find($event->messageId);

        if ($conversation === null || $message === null || $conversation->contact === null) {
            return;
        }

        // Generated here and stored, so that when the contact replies quoting
        // it, ingestion has something to match. This column is the hinge the
        // two directions turn on: ingestion reads it, and it only ever holds
        // anything because sending writes it.
        $messageId = $message->source_message_id ?? $this->generateMessageId($conversation);

        if ($message->source_message_id === null) {
            $message->forceFill(['source_message_id' => $messageId])->save();
        }

        try {
            Mail::to($conversation->contact->email)->send(new ConversationReply(
                conversation: $conversation,
                message: $message,
                messageId: $messageId,
                inReplyTo: $this->lastInboundMessageId($conversation, $message),
            ));

            $message->forceFill(['delivered_at' => now(), 'delivery_error' => null])->save();
        } catch (Throwable $e) {
            // Recorded on the message rather than left to failed_jobs, so the
            // agent who wrote it can be shown that it didn't arrive. Rethrown
            // so the queue still retries.
            $message->forceFill(['delivery_error' => $e->getMessage()])->save();

            throw $e;
        }
    }

    /**
     * The contact's most recent message, which is what their client will have
     * threaded on. Falls back to nothing for a conversation an agent opened.
     */
    private function lastInboundMessageId(Conversation $conversation, Message $reply): ?string
    {
        return $conversation->messages()
            ->where('id', '<', $reply->id)
            ->where('author_type', 'contact')
            ->whereNotNull('source_message_id')
            ->latest('id')
            ->value('source_message_id');
    }

    /** Domain-qualified so it's globally unique, as the RFC expects. */
    private function generateMessageId(Conversation $conversation): string
    {
        $domain = Str::after($conversation->inbox->address, '@');

        return sprintf('%s.%s@%s', $conversation->getKey(), Str::lower(Str::random(16)), $domain);
    }
}
