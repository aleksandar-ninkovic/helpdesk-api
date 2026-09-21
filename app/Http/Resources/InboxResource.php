<?php

namespace App\Http\Resources;

use App\Models\Inbox;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Inbox
 */
class InboxResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'channel' => $this->channel,
            'address' => $this->address,
            // The raw template, tokens and all. Rendering it needs a
            // conversation, which the admin screen does not have.
            'signature' => $this->signature,
            'assignment_strategy' => $this->assignment_strategy,
            // Only on the admin screen, which loads the relation; the
            // conversation filter has no use for it.
            'members' => $this->whenLoaded('members', fn () => $this->members->map(fn ($member) => [
                'id' => $member->id,
                'name' => $member->name,
            ])->values()),
        ];
    }
}
