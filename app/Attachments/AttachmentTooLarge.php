<?php

namespace App\Attachments;

use RuntimeException;

/**
 * Thrown rather than silently truncating or skipping.
 *
 * An attachment quietly dropped is worse than a visible failure: the agent
 * sees a message that reads as though a file came with it, and never learns
 * one didn't.
 */
class AttachmentTooLarge extends RuntimeException
{
    /**
     * @param  string  $filename  named in the message, so the agent knows which
     *                            of several files was refused
     */
    public function __construct(
        public readonly string $filename,
        public readonly int $size,
        public readonly int $limit,
    ) {
        parent::__construct(sprintf(
            'Attachment "%s" is %d bytes, over the %d byte limit.',
            $filename,
            $size,
            $limit,
        ));
    }
}
