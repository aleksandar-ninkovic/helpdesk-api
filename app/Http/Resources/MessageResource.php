<?php

namespace App\Http\Resources;

use App\Messages\QuotedText;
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
        // Computed here rather than stored, so the row keeps exactly what
        // arrived and a better heuristic later applies to every old message
        // without a backfill. body_text is the part someone wrote; the thread
        // they quoted underneath is separate, so a client that renders only
        // body_text is already correct.
        $body = app(QuotedText::class)->split((string) $this->body_text);

        return [
            'id' => $this->id,
            'visibility' => $this->visibility,
            'body_text' => $body['visible'],
            'body_quoted' => $body['quoted'],
            'body_html' => $this->body_html,
            'author' => $this->whenLoaded('author', fn () => [
                // Flattened to a kind + name rather than exposing the morph
                // columns, so clients don't couple to the alias values.
                'kind' => $this->author instanceof Contact ? 'contact' : 'agent',
                'name' => $this->author->name,
            ]),
            // Inline parts are excluded: they are the images embedded in an
            // HTML body, usually a signature logo, and listing them would bury
            // the document someone actually sent.
            'attachments' => AttachmentResource::collection(
                $this->whenLoaded('attachments', fn () => $this->attachments->reject->isInline())
            ),
            // Null on inbound messages, which we never sent.
            'delivered_at' => $this->delivered_at,
            'delivery_error' => $this->delivery_error,
            'created_at' => $this->created_at,
        ];
    }
}
