<?php

namespace App\Policies;

use App\Models\Inbox;
use App\Models\User;

/**
 * Access within a tenant. Cross-tenant access isn't checked here — TenantScope
 * makes another tenant's inbox unloadable in the first place, so a policy that
 * re-checked it would be dead code hiding the real rule.
 */
class InboxPolicy
{
    /**
     * Whether to show an inbox list at all. Which inboxes appear in it is
     * decided per inbox by view(), so this is deliberately open.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Whether this person may work this inbox.
     *
     * @return bool true for owners and admins, who reach every inbox in the
     *              tenant, and for agents who have been staffed on this one
     */
    public function view(User $user, Inbox $inbox): bool
    {
        return $user->hasFullTenantAccess() || $this->isMember($user, $inbox);
    }

    /** Creating an inbox is tenant configuration rather than day-to-day work. */
    public function create(User $user): bool
    {
        return $user->hasFullTenantAccess();
    }

    /** Renaming, re-addressing, restaffing or signing an inbox. Configuration. */
    public function update(User $user, Inbox $inbox): bool
    {
        return $user->hasFullTenantAccess();
    }

    /**
     * Admin-only. The controller refuses separately while the inbox still
     * holds conversations, since the foreign key would cascade over them.
     */
    public function delete(User $user, Inbox $inbox): bool
    {
        return $user->hasFullTenantAccess();
    }

    /**
     * Uses an exists() query rather than loading the relation, so this stays
     * one cheap lookup when called per-conversation in a list.
     */
    private function isMember(User $user, Inbox $inbox): bool
    {
        return $user->inboxes()->whereKey($inbox->getKey())->exists();
    }
}
