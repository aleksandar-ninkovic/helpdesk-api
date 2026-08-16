<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

/**
 * Who may act on whom, within a tenant.
 *
 * One rule underlies all of it: you may act on someone who ranks below you.
 * Owner outranks admin outranks agent. Everything else follows without being
 * enumerated — an admin can deactivate an agent but not a peer, only the owner
 * can make or unmake an admin, and the owner can't be touched at all.
 *
 * The self-check matters as much as the rank one: without it an owner could
 * demote themselves and leave a tenant with nobody able to promote anyone, and
 * an admin could deactivate themselves out of the ability to undo it.
 *
 * Cross-tenant access isn't checked here — TenantScope makes another tenant's
 * user unloadable, so restating it would be dead code hiding the real rule.
 */
class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    /** Changing someone's role. */
    public function update(User $actor, User $target): bool
    {
        return $this->mayAct($actor, $target);
    }

    public function deactivate(User $actor, User $target): bool
    {
        return $this->mayAct($actor, $target);
    }

    public function reactivate(User $actor, User $target): bool
    {
        return $this->mayAct($actor, $target);
    }

    /**
     * The role being assigned must also rank below the actor, or an admin
     * could promote an agent to admin — granting authority they don't have
     * themselves, which is the same escalation by a longer route.
     */
    public function assignRole(User $actor, User $target, UserRole $role): bool
    {
        return $this->mayAct($actor, $target) && $actor->role->outranks($role);
    }

    private function mayAct(User $actor, User $target): bool
    {
        if ($actor->is($target)) {
            return false;
        }

        return $actor->role->outranks($target->role);
    }
}
