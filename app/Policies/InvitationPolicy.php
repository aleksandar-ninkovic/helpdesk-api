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
    /** Seeing who has been invited and not yet accepted. */
    public function viewAny(User $user): bool
    {
        return $user->hasFullTenantAccess();
    }

    /** Inviting a colleague, which is the only way an account is created. */
    public function create(User $user): bool
    {
        return $user->hasFullTenantAccess();
    }

    /** Revoking an invitation before it is accepted. */
    public function delete(User $user, Invitation $invitation): bool
    {
        return $user->hasFullTenantAccess();
    }
}
