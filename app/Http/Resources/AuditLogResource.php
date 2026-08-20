<?php

namespace App\Http\Resources;

use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AuditLog
 */
class AuditLogResource extends JsonResource
{
    /**
     * The actor's name is resolved here, from the live user row, rather than
     * stored on the entry. That is the "prefer ids to copies" rule paying off:
     * the log keeps an id, the name is looked up when someone reads it, and
     * erasing a person removes the name from every entry at once without
     * touching a table nobody is allowed to rewrite.
     *
     * A deactivated user still resolves — the trail has to outlive the account
     * — and a genuinely deleted one comes back null, which reads as "no longer
     * a user here" rather than as a broken row.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'action' => $this->action,
            'actor' => $this->whenLoaded('actor', fn () => $this->actor === null ? null : [
                'id' => $this->actor->getKey(),
                'name' => $this->actor->name,
            ]),
            // Type and id rather than a rendered label: the subject may be one
            // of several models, and some of them no longer exist by the time
            // this is read — which is exactly when the entry matters most.
            'subject_type' => $this->subject_type,
            'subject_id' => $this->subject_id,
            'meta' => $this->meta,
            'created_at' => $this->created_at,
        ];
    }
}
