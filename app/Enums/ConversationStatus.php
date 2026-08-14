<?php

namespace App\Enums;

enum ConversationStatus: string
{
    /** Needs someone on the team to act. */
    case Open = 'open';

    /** Waiting on the contact to come back. */
    case Pending = 'pending';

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
}
