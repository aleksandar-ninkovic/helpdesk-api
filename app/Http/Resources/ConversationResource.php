<?php

namespace App\Http\Resources;

use App\Models\Conversation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Conversation
 */
class ConversationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'subject' => $this->subject,
            'status' => $this->status,
            'priority' => $this->priority,
            'last_message_at' => $this->last_message_at,
            // Null unless snoozed, which is what the thread view keys off to
            // show when it comes back rather than just that it is away.
            'snoozed_until' => $this->snoozed_until,
            'created_at' => $this->created_at,
            // Only present on search results, where it carries the matching
            // fragment with the matched terms marked up.
            'search_snippet' => $this->whenNotNull($this->search_snippet),
            'tags' => TagResource::collection($this->whenLoaded('tags')),
            'inbox' => InboxResource::make($this->whenLoaded('inbox')),
            'contact' => ContactResource::make($this->whenLoaded('contact')),
            'assignee' => $this->whenLoaded('assignee', fn () => [
                'id' => $this->assignee?->id,
                'name' => $this->assignee?->name,
            ]),
            'messages' => MessageResource::collection($this->whenLoaded('messages')),
        ];
    }
}
