<?php

namespace App\Events;

use App\Enums\MessageVisibility;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A message was added to a conversation — inbound from a contact, or an
 * agent's reply or internal note.
 *
 * Primitives only, deliberately. A queued listener serialises the event it
 * was handed, so carrying an Eloquent model would put the model — and the
 * database it belongs to — inside the payload, coupling every consumer to
 * this application's classes. Ids and scalars can be read by a consumer that
 * shares no code with us, which is the point of putting a broker in between.
 *
 * Consumers that need more re-read it themselves, inside the tenant context
 * QueueTenancy restores for them.
 */
final readonly class MessageRecorded
{
    use Dispatchable;

    public function __construct(
        public int $tenantId,
        public int $conversationId,
        public int $messageId,
        public int $inboxId,
        public ?int $assigneeId,
        /** 'contact' for inbound, 'user' for an agent — the morph map alias. */
        public string $authorType,
        public int $authorId,
        public MessageVisibility $visibility,
    ) {}

    public function authoredByAgent(): bool
    {
        return $this->authorType === 'user';
    }
}
