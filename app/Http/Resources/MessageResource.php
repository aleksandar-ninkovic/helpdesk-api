<?php

namespace App\Http\Resources;

use App\Models\Contact;
use App\Models\Message;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Message
 */
class MessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'visibility' => $this->visibility,
            'body_text' => $this->body_text,
            'body_html' => $this->body_html,
            'author' => $this->whenLoaded('author', fn () => [
                // Flattened to a kind + name rather than exposing the morph
                // columns, so clients don't couple to the alias values.
                'kind' => $this->author instanceof Contact ? 'contact' : 'agent',
                'name' => $this->author->name,
            ]),
            // Null on inbound messages, which we never sent.
            'delivered_at' => $this->delivered_at,
            'delivery_error' => $this->delivery_error,
            'created_at' => $this->created_at,
        ];
    }
}
