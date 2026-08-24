<?php

namespace App\Policies;

use App\Models\Tag;
use App\Models\User;

/**
 * Agents extend the vocabulary; admins curate it.
 *
 * That split is what makes shipping without a permission setting reasonable.
 * Creating a tag is additive and reversible — the worst case is a duplicate,
 * and merge exists precisely for that. Renaming, merging and deleting change
 * or remove what every colleague already applied, and are not reversible by
 * the person who did them.
 */
class TagPolicy
{
    /**
     * Adding to the vocabulary, which any agent may do.
     *
     * Additive and reversible: the worst case is a duplicate, and merge exists
     * for exactly that.
     */
    public function create(User $user): bool
    {
        return true;
    }

    /** Renaming changes what every colleague already applied, so it is curation. */
    public function update(User $user, Tag $tag): bool
    {
        return $user->hasFullTenantAccess();
    }

    /** Folding one tag into another and moving everything that carried it. */
    public function merge(User $user, Tag $tag): bool
    {
        return $user->hasFullTenantAccess();
    }

    /** Deleting unapplies the tag everywhere, and the person who did it cannot undo that. */
    public function delete(User $user, Tag $tag): bool
    {
        return $user->hasFullTenantAccess();
    }
}
