<?php

namespace App\Actions;

use App\Enums\ConversationStatus;
use App\Models\Conversation;
use App\Notifications\SnoozeEndedNotification;
use App\Tenancy\TenantContext;

/**
 * Brings a snoozed conversation back into the queue.
 *
 * Two callers, for the two ways a snooze ends: the scheduler, when the time
 * arrives, and the ingestion path, when the contact writes back before it
 * does. Both go through here so "waking" means one thing and clearing the
 * columns cannot be forgotten on one of the paths.
 */
class WakeConversation
{
    public function __construct(private TenantContext $context) {}

    /**
     * Returns the conversation to Open and clears the snooze.
     *
     * @param  bool  $notify  whether to tell the person who snoozed it. True
     *                        for the timer, since nothing else would say so.
     *                        False when a contact's reply woke it: that reply
     *                        already raises a notification of its own, and two
     *                        for one event reads as a bug.
     */
    public function __invoke(Conversation $conversation, bool $notify = false): Conversation
    {
        $snoozedBy = $notify ? $conversation->snoozedBy : null;

        // Always Open, never the status it held before. Nothing records what
        // that was, on purpose: a reminder that fires and puts the thread back
        // into "waiting on the customer" has reminded nobody of anything.
        $conversation->forceFill([
            'status' => ConversationStatus::Open,
            'snoozed_until' => null,
            'snoozed_by_id' => null,
        ])->save();

        // Only someone who can still act on it. A deactivated account keeps
        // its conversations but cannot work them, so the reminder would sit
        // unread in a mailbox nobody opens.
        if ($snoozedBy !== null && $snoozedBy->isActive()) {
            $snoozedBy->notify(new SnoozeEndedNotification(
                tenantSlug: $this->context->currentOrFail()->slug,
                conversationId: $conversation->getKey(),
                subject: (string) $conversation->subject,
            ));
        }

        return $conversation;
    }
}
