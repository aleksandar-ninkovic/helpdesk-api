<?php

namespace App\Actions;

use App\Models\Tag;
use App\Models\Taggable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Folds one tag into another and deletes it.
 *
 * The mechanism the rest of the tagging design leans on. Normalising names and
 * steering people toward existing tags prevents the easy duplicates — the ones
 * born of not knowing a tag already existed — but not the real ones: two
 * agents genuinely disagree about `refund` and `refund-request`, and nothing
 * settles that at the moment of typing. Vocabularies stay usable because
 * somebody tidies them, so tidying has to be cheap.
 *
 * Built in the first pass on purpose. Retrofitting it after a few thousand
 * taggings is exactly when it is most needed and least pleasant to write.
 */
class MergeTags
{
    /**
     * Everything carrying $loser ends up carrying $winner, and $loser is gone.
     *
     * @return int how many things moved
     */
    public function __invoke(Tag $loser, Tag $winner): int
    {
        if ($loser->is($winner)) {
            throw new RuntimeException('A tag cannot be merged into itself.');
        }

        if ($loser->tenant_id !== $winner->tenant_id) {
            // Not reachable through the API, which resolves both inside one
            // tenant. Stated anyway: this is the one operation that could
            // rewrite another tenant's data, and it deletes as it goes.
            throw new RuntimeException('Tags from different tenants cannot be merged.');
        }

        return DB::transaction(function () use ($loser, $winner) {
            $moved = 0;

            foreach ($loser->taggables()->get() as $taggable) {
                // Already carries the winner, so moving this row would violate
                // the unique index. The row is simply dropped: the thing ends
                // up tagged once, which is what merging two tags means.
                $duplicate = Taggable::query()
                    ->where('tag_id', $winner->getKey())
                    ->where('taggable_type', $taggable->taggable_type)
                    ->where('taggable_id', $taggable->taggable_id)
                    ->exists();

                if ($duplicate) {
                    $taggable->delete();

                    continue;
                }

                $taggable->update(['tag_id' => $winner->getKey()]);
                $moved++;
            }

            $loser->delete();

            return $moved;
        });
    }
}
