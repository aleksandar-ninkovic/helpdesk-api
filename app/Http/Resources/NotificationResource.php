<?php

namespace App\Http\Resources;

use App\Models\Notification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Notification
 */
class NotificationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'conversation_id' => $this->data['conversation_id'] ?? null,
            'subject' => $this->data['subject'] ?? null,
            'author_name' => $this->data['author_name'] ?? null,
            // 'internal' marks a colleague's note rather than a customer's
            // reply, which the list renders differently.
            'visibility' => $this->data['visibility'] ?? null,
            'read_at' => $this->read_at,
            'created_at' => $this->created_at,
        ];
    }
}
