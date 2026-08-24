<?php

namespace App\Enums;

/**
 * Who someone is. The first three are tenant roles and require a tenant;
 * PlatformAdmin is the opposite and must have none — see
 * User::assertRoleMatchesTenancy().
 */
enum UserRole: string
{
    /** The tenant's principal. Full reach, and can't be demoted by an admin. */
    case Owner = 'owner';

    /** Full reach within their tenant: users, inboxes, every conversation. */
    case Admin = 'admin';

    /** Reaches only the inboxes they've been granted access to. */
    case Agent = 'agent';

    /**
     * Platform staff, belonging to no tenant. Provisions tenants; deliberately
     * has no route into any tenant's conversations.
     */
    case PlatformAdmin = 'platform_admin';

    /** Everything in the tenant, rather than only assigned inboxes. */
    public function grantsFullTenantAccess(): bool
    {
        return in_array($this, [self::Owner, self::Admin], true);
    }

    /** Roles that exist inside a tenant, and so require a tenant_id. */
    public function isTenantRole(): bool
    {
        return $this !== self::PlatformAdmin;
    }

    /** Roles an owner or admin may hand out when inviting. */
    public function isInvitable(): bool
    {
        return $this->isTenantRole() && $this !== self::Owner;
    }

    /**
     * How much authority the role carries, for comparing two people.
     *
     * Only the ordering matters, not the numbers. PlatformAdmin sits outside
     * this entirely — it belongs to no tenant, so it never appears on either
     * side of a comparison — and is given the lowest rank so that a mistaken
     * comparison denies rather than permits.
     */
    public function rank(): int
    {
        return match ($this) {
            self::Owner => 3,
            self::Admin => 2,
            self::Agent => 1,
            self::PlatformAdmin => 0,
        };
    }

    /**
     * Whether this role sits strictly above another.
     *
     * Strictly: a role never outranks itself, which is what stops an admin
     * acting on a peer or promoting anyone to their own level.
     *
     * @return bool true only when this role ranks higher than the given one
     */
    public function outranks(self $other): bool
    {
        return $this->rank() > $other->rank();
    }
}
