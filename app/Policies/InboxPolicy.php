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
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Inbox $inbox): bool
    {
        return $user->hasFullTenantAccess() || $this->isMember($user, $inbox);
    }

    public function create(User $user): bool
    {
        return $user->hasFullTenantAccess();
    }

    public function update(User $user, Inbox $inbox): bool
    {
        return $user->hasFullTenantAccess();
    }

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
