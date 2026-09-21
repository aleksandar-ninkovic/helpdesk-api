<?php

namespace App\Enums;

enum ConversationStatus: string
{
    /** Needs someone on the team to act. */
    case Open = 'open';

    /** Waiting on the contact to come back. */
    case Pending = 'pending';

    /**
     * Deliberately out of the queue until a time, then back in it.
     *
     * Distinct from Pending, which waits on a person rather than a clock. The
     * previous status is not kept: waking always returns a conversation to
     * Open, because the point of a reminder is that it needs attention now.
     */
    case Snoozed = 'snoozed';

    /** Dealt with, but still reopenable by a new inbound message. */
    case Resolved = 'resolved';

    /** Deliberately ended; a new message starts a new conversation. */
    case Closed = 'closed';

    /**
     * Whether an inbound message should pull this conversation back into the
     * queue rather than starting a fresh one.
     */
    public function reopensOnReply(): bool
    {
        return $this !== self::Closed;
    }

    /**
     * Whether a conversation in this status is waiting for work right now.
     *
     * Snoozed is the one status that is deliberately not: it is the whole
     * point. Used by the least-busy assignment strategy, which must not count
     * a conversation somebody put down until Friday as load they are carrying
     * today.
     */
    public function needsAttention(): bool
    {
        return $this === self::Open || $this === self::Pending;
    }

    /**
     * The statuses that count as somebody's current workload.
     *
     * Derived rather than listed at each call site, so a new status is a
     * decision made once here instead of a query somewhere that quietly keeps
     * the old answer.
     *
     * @return list<self>
     */
    public static function needingAttention(): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $status) => $status->needsAttention(),
        ));
    }
}
