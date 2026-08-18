<?php

namespace App\Mail\Ingestion;

/**
 * An email reduced to the parts this application cares about.
 *
 * Exists so nothing downstream knows which library did the parsing, or that
 * MIME was involved at all. When a real provider is wired up and posts JSON
 * instead of raw MIME, it produces one of these and everything after it is
 * unchanged.
 */
final readonly class ParsedEmail
{
    /**
     * @param  list<string>  $recipients  every To and Cc address, lowercased
     * @param  list<string>  $references  ids from In-Reply-To and References,
     *                                    most recent first
     * @param  list<ParsedAttachment>  $attachments
     */
    public function __construct(
        public ?string $messageId,
        public string $fromEmail,
        public ?string $fromName,
        public array $recipients,
        public ?string $subject,
        public string $bodyText,
        public ?string $bodyHtml,
        public array $references,
        public array $attachments = [],
    ) {}

    /**
     * The headers worth keeping on the message itself. Not the whole set —
     * this is for answering "why did it thread that way?", not for rebuilding
     * the original, which is what inbound_emails.raw is for.
     *
     * @return array<string, mixed>
     */
    public function channelMetadata(): array
    {
        return [
            'message_id' => $this->messageId,
            'from' => $this->fromEmail,
            'recipients' => $this->recipients,
            'references' => $this->references,
        ];
    }
}
