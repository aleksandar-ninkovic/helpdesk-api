<?php

namespace App\Mail\Ingestion;

/**
 * One file carried by an inbound email.
 *
 * Bytes are held in memory rather than streamed. Fine at the sizes mail
 * providers accept, and it keeps the parser's output a plain value that
 * nothing downstream has to close or rewind. Worth revisiting if the size
 * limit ever rises much past what email allows.
 */
final readonly class ParsedAttachment
{
    /**
     * @param  ?string  $contentId  set for inline images, which belong to the
     *                              body rather than being files in their own right
     */
    public function __construct(
        public string $filename,
        public ?string $mimeType,
        public string $contents,
        /** 'inline' for images referenced from the HTML body, else 'attachment'. */
        public string $disposition,
        /** The cid: an HTML body would refer to this part by, when inline. */
        public ?string $contentId,
    ) {}
}
