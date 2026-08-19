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
    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Tag $tag): bool
    {
        return $user->hasFullTenantAccess();
    }

    public function merge(User $user, Tag $tag): bool
    {
        return $user->hasFullTenantAccess();
    }

    public function delete(User $user, Tag $tag): bool
    {
        return $user->hasFullTenantAccess();
    }
}
