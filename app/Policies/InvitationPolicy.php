<?php

namespace App\Policies;

use App\Models\Invitation;
use App\Models\User;

/**
 * Only owners and admins onboard colleagues. Cross-tenant access isn't
 * checked here — TenantScope makes another tenant's invitation unloadable,
 * so restating it would be dead code hiding the real rule.
 */
class InvitationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasFullTenantAccess();
    }

    public function create(User $user): bool
    {
        return $user->hasFullTenantAccess();
    }

    public function delete(User $user, Invitation $invitation): bool
    {
        return $user->hasFullTenantAccess();
    }
}
