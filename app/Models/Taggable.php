<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One application of a tag to something.
 *
 * A model rather than a bare pivot because it carries who applied it, which an
 * audit trail will want and a plain `belongsToMany` would make awkward to
 * reach.
 *
 * @property int $tag_id
 */
class Taggable extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tag_id', 'taggable_type', 'taggable_id', 'applied_by_id'];

    /**
     * @return BelongsTo<Tag, $this>
     */
    public function tag(): BelongsTo
    {
        return $this->belongsTo(Tag::class);
    }

    /**
     * Whatever carries the tag — a Conversation or a Contact today.
     *
     * @return MorphTo<Model, $this>
     */
    public function taggable(): MorphTo
    {
        return $this->morphTo();
    }
}
