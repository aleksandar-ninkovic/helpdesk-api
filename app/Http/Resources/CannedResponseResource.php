<?php

namespace App\Http\Resources;

use App\Models\CannedResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CannedResponse
 */
class CannedResponseResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'shortcode' => $this->shortcode,
            // The raw template, placeholders and all. Rendering needs a
            // conversation, so it happens on its own endpoint.
            'body' => $this->body,
            'shared' => $this->isShared(),
            // Only meaningful on the admin listing; null for shared ones.
            'owner_name' => $this->whenLoaded('owner', fn () => $this->owner?->name),
            'promotable' => $request->user()?->can('promote', $this->resource) ?? false,
            // Whether the agent asking may change it, so the UI doesn't have
            // to reimplement the policy to decide what to show.
            'editable' => $request->user()?->can('update', $this->resource) ?? false,
        ];
    }
}
