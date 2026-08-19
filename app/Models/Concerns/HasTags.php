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
        return $this->morphToMany(Tag::class, 'taggable')
            ->withPivotValue('tenant_id', $this->tenant_id)
            ->withPivot('applied_by_id')
            ->withTimestamps()
            ->orderBy('name');
    }
}
