<?php

namespace App\Policies;

use App\Models\User;

/**
 * Tenants are provisioned by platform staff only. Tenant users never reach
 * these routes anyway — they can't authenticate on the central domain — but
 * the rule is stated rather than left to that.
 */
class TenantPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isPlatformAdmin();
    }

    public function create(User $user): bool
    {
        return $user->isPlatformAdmin();
    }
}
