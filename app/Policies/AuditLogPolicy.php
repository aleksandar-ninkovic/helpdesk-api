<?php

namespace App\Policies;

use App\Models\User;

/**
 * Reading the audit log is an administrative act, not a staff one.
 *
 * An agent seeing every role change and every revoked invitation would learn
 * things about their colleagues that no part of their job needs, and the log
 * exists to hold administrators to account rather than to inform the team.
 *
 * There is no create, update or delete, deliberately. The table is written by
 * the actions being recorded and by nothing else; a policy method here would
 * imply an endpoint that must never exist.
 */
class AuditLogPolicy
{
    /**
     * Whether this person may read the log at all.
     *
     * There is no per-entry check: the log is read whole or not at all, and
     * entries carry ids rather than content, so there is nothing to narrow.
     *
     * @return bool true for owners and admins only
     */
    public function viewAny(User $user): bool
    {
        return $user->hasFullTenantAccess();
    }
}
