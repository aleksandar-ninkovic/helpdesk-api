<?php

namespace App\Policies;

use App\Models\Tenant;
use App\Models\User;

/**
 * Tenants are provisioned by platform staff only. Tenant users never reach
 * these routes anyway — they can't authenticate on the central domain — but
 * the rule is stated rather than left to that.
 */
class TenantPolicy
{
    /** Listing every tenant on the platform. */
    public function viewAny(User $user): bool
    {
        return $user->isPlatformAdmin();
    }

    /** Provisioning a new tenant, which is platform work rather than tenant work. */
    public function create(User $user): bool
    {
        return $user->isPlatformAdmin();
    }

    /**
     * Settings that belong to the tenant as a whole, rather than to one of the
     * things inside it — business hours today, and whatever else is
     * tenant-wide later.
     */
    public function administer(User $user, Tenant $tenant): bool
    {
        return $user->hasFullTenantAccess() && $user->tenant_id === $tenant->getKey();
    }
}
