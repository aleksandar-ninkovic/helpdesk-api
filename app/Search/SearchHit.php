<?php

namespace App\Search;

/**
 * One conversation the index matched, with the message that matched best.
 *
 * Deliberately ids and text rather than models: this is what would cross the
 * wire if search ever moves out of the application, and a DTO here means that
 * move doesn't change the shape of anything downstream.
 */
readonly class SearchHit
{
    public function __construct(
        public int $conversationId,
        public int $messageId,
        /** The matching fragment, with the matched terms marked. */
        public ?string $snippet,
        public float $score,
    ) {}
}
