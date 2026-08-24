<?php

namespace App\Policies;

use App\Models\CannedResponse;
use App\Models\User;

/**
 * Who may change a canned response.
 *
 * Reading is handled by the visibleTo scope rather than here: a response an
 * agent cannot see is absent from their list, which is a filtering question,
 * not an authorization one.
 */
class CannedResponsePolicy
{
    /**
     * Shared responses are the tenant's voice — the approved wording for a
     * refund, an apology, a renewal. Letting any agent rewrite one changes
     * what every colleague sends without them knowing.
     */
    public function create(User $user, bool $shared = false): bool
    {
        return $shared ? $user->hasFullTenantAccess() : true;
    }

    /**
     * Editing the wording of a response.
     *
     * @return bool for a shared response, true only for owners and admins;
     *              for a personal one, true only for the agent who owns it
     */
    public function update(User $user, CannedResponse $response): bool
    {
        return $response->isShared()
            ? $user->hasFullTenantAccess()
            : $response->user_id === $user->getKey();
    }

    /** The same rule as update: being able to change it is being able to remove it. */
    public function delete(User $user, CannedResponse $response): bool
    {
        return $this->update($user, $response);
    }

    /**
     * Publishing someone's personal response to the whole tenant.
     *
     * Deliberately narrower than update: an admin may decide a good snippet
     * should be everyone's, without gaining the right to rewrite an agent's
     * private drafts. Promotion moves rather than copies — a shared response
     * is visible to its author too, so nothing is taken away, and there is no
     * second copy to drift.
     */
    public function promote(User $user, CannedResponse $response): bool
    {
        return $user->hasFullTenantAccess() && ! $response->isShared();
    }

    /** Seeing every agent's personal responses, in order to promote them. */
    public function viewAll(User $user): bool
    {
        return $user->hasFullTenantAccess();
    }
}
