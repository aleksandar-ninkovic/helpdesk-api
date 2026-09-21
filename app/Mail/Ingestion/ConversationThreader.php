<?php

namespace App\Mail\Ingestion;

use App\Actions\WakeConversation;
use App\Enums\ConversationStatus;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\Message;

/**
 * Decides whether an inbound email continues a conversation or starts one.
 *
 * Strictly by header: the ids in In-Reply-To and References are matched
 * against messages already stored. No subject or sender guessing.
 *
 * That's a deliberate bias. A client that mangles headers will split a thread,
 * which an agent can see and understand. Guessing on subject would sometimes
 * merge two unrelated conversations from the same person, which they'd have no
 * way to undo. Wrong in the recoverable direction.
 *
 * Runs inside the tenant's context, so every query here is scoped and a
 * reference to another tenant's message simply doesn't match.
 */
class ConversationThreader
{
    public function __construct(private WakeConversation $wake) {}

    /**
     * Finds the conversation an inbound email belongs to, or starts one.
     *
     * Header-based and deliberately conservative: a mangled header splits a
     * thread, which an agent can see and fix, where guessing on subject merges
     * two unrelated conversations, which they cannot undo.
     */
    public function resolve(ParsedEmail $email, Inbox $inbox, Contact $contact): Conversation
    {
        $parent = $this->parentConversation($email)?->resolveMerged();

        // A reply pulls its conversation back into the queue, unless it was
        // closed, which is the one status meaning "this is finished". Replying
        // to a closed thread starts a new conversation rather than resurrecting
        // it, so an ancient thread can't come back to life because someone
        // replied to an old email.
        if ($parent !== null && $parent->status->reopensOnReply()) {
            if ($parent->status === ConversationStatus::Snoozed) {
                // The contact wrote back before the timer did. Through the
                // same action as the scheduler so the snooze columns cannot be
                // left set on one path and cleared on the other, and without a
                // notification: the message itself raises one, and two for a
                // single reply reads as a bug rather than as thoroughness.
                ($this->wake)($parent, notify: false);
            } elseif ($parent->status !== ConversationStatus::Open) {
                $parent->update(['status' => ConversationStatus::Open]);
            }

            return $parent;
        }

        return Conversation::create([
            'inbox_id' => $inbox->id,
            'contact_id' => $contact->id,
            'subject' => $email->subject,
            'status' => ConversationStatus::Open,
        ]);
    }

    /**
     * Walks In-Reply-To and References back to a message we sent.
     *
     * May return a conversation that has since been merged away; the caller
     * resolves that, because a tagged reply address handed out before a merge
     * is still sitting in someone's mailbox and has to keep working.
     *
     * @return ?Conversation null when no referenced id matches, which is how a
     *                       genuinely new thread is recognised
     */
    private function parentConversation(ParsedEmail $email): ?Conversation
    {
        // A tagged reply address names its conversation outright, so it beats
        // the header chain: headers are what a client might have mangled,
        // whereas the tag came back exactly as we sent it.
        //
        // Still resolved through a scoped query: this runs inside the tenant
        // the recipient address resolved to, so a guessed or stale tag naming
        // another tenant's conversation simply finds nothing.
        foreach ($email->recipients as $recipient) {
            $id = ReplyAddress::conversationId($recipient);

            if ($id !== null) {
                $tagged = Conversation::find($id);

                if ($tagged !== null) {
                    return $tagged;
                }
            }
        }

        if ($email->references === []) {
            return null;
        }

        // The parser orders these nearest-ancestor first. FIELD() preserves
        // that order, so when a reply references a whole chain we happen to
        // hold several messages from, the closest one wins.
        $placeholders = implode(',', array_fill(0, count($email->references), '?'));

        $message = Message::query()
            ->whereIn('source_message_id', $email->references)
            ->orderByRaw("FIELD(source_message_id, {$placeholders})", $email->references)
            ->first();

        return $message?->conversation;
    }
}
