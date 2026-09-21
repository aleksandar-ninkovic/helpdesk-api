<?php

namespace App\Actions;

use App\Enums\ConversationStatus;
use App\Models\Conversation;
use App\Models\User;
use DateTimeInterface;
use LogicException;

/**
 * Puts a conversation down until a time.
 *
 * Snoozing is not the same as resolving and not the same as marking pending.
 * Pending waits on a person; this waits on a clock, and the clock is what
 * brings it back whether or not anybody remembers it exists.
 */
class SnoozeConversation
{
    /**
     * @param  DateTimeInterface  $until  when it should come back, in UTC; the
     *                                    caller is responsible for having
     *                                    translated any tenant-local intent
     * @param  ?User  $by  who to tell when it wakes, usually the person asking
     *
     * @throws LogicException when the time has already passed, which would
     *                        otherwise produce a conversation that vanishes
     *                        from the queue until the next scheduler tick
     */
    public function __invoke(Conversation $conversation, DateTimeInterface $until, ?User $by = null): Conversation
    {
        if ($until <= now()) {
            throw new LogicException('A conversation cannot be snoozed until a time that has passed.');
        }

        // Closed is the one status that means "this is finished". Snoozing it
        // would schedule a conversation to reappear that somebody deliberately
        // ended, which is the opposite of what either action means.
        if ($conversation->status === ConversationStatus::Closed) {
            throw new LogicException('A closed conversation cannot be snoozed.');
        }

        $conversation->forceFill([
            'status' => ConversationStatus::Snoozed,
            'snoozed_until' => $until,
            'snoozed_by_id' => $by?->getKey(),
        ])->save();

        return $conversation;
    }
}
