<?php

namespace App\Http\Resources;

use App\Models\Tag;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Tag
 */
class TagResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'colour' => $this->colour,
            // Only on the listing, which loads it. The tail of once-used tags
            // is where duplicates live, so this is what makes tidying
            // targeted rather than a trawl.
            'usage_count' => $this->whenCounted('taggables'),
            'curatable' => $request->user()?->can('update', $this->resource) ?? false,
        ];
    }
}
