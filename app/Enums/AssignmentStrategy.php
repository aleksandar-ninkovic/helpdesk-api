<?php

namespace App\Enums;

/**
 * How an inbox picks an owner for a conversation nobody has taken.
 *
 * Set per inbox rather than per tenant: a billing queue two people share and a
 * general support queue twelve people share want different answers, and the
 * inbox is already the unit membership is granted on.
 */
enum AssignmentStrategy: string
{
    /** Nobody is picked. Conversations wait in the unassigned queue. */
    case Manual = 'manual';

    /** Each member in turn, so the number handed out evens up over time. */
    case RoundRobin = 'round_robin';

    /** Whoever is currently holding the fewest conversations that need work. */
    case LeastBusy = 'least_busy';

    /**
     * Whether this strategy picks someone on its own.
     *
     * Manual is the default and has to stay the default: switching an existing
     * inbox to automatic assignment is a decision someone makes, not something
     * a migration does to them.
     */
    public function isAutomatic(): bool
    {
        return $this !== self::Manual;
    }
}
