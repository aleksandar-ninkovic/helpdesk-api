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
            // Only on the admin screen, which loads the relation; the
            // conversation filter has no use for it.
            'members' => $this->whenLoaded('members', fn () => $this->members->map(fn ($member) => [
                'id' => $member->id,
                'name' => $member->name,
            ])->values()),
        ];
    }
}
