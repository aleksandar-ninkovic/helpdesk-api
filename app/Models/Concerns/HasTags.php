<?php

namespace App\Models\Concerns;

use App\Models\Tag;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

/**
 * Applied to conversations and contacts, which share one vocabulary.
 *
 * The pivot carries who applied the tag, so it is named explicitly rather than
 * left to the default — otherwise attaching would silently drop that column.
 */
trait HasTags
{
    /**
     * @return MorphToMany<Tag, $this>
     */
    public function tags(): MorphToMany
    {
        // withPivotValue rather than relying on BelongsToTenant: attaching
        // writes the pivot row directly, without ever making a model, so the
        // creating hook that normally stamps tenant_id never runs. Taking it
        // from the parent is also stricter than the current context — a
        // conversation's tags belong to the conversation's tenant, whoever
        // happens to be asking.
        $relation = $this->morphToMany(Tag::class, 'taggable')
            ->withPivot('applied_by_id')
            ->withTimestamps()
            ->orderBy('name');

        // Only when there is one to give. Eager loading builds this relation
        // from a constraint-free instance whose tenant_id is null, and
        // withPivotValue rejects null outright — while reads don't need it
        // anyway, since the join is by owner. Writes always happen on a loaded
        // model, which has it.
        return $this->tenant_id === null
            ? $relation
            : $relation->withPivotValue('tenant_id', $this->tenant_id);
    }
}
