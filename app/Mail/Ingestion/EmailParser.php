<?php

namespace App\Mail\Ingestion;

use ZBateson\MailMimeParser\MailMimeParser;
use ZBateson\MailMimeParser\Message as MimeMessage;

/**
 * Raw MIME to a ParsedEmail. The only place that knows about the parsing
 * library.
 */
class EmailParser
{
    /** @param  QuotedText  $quoted  splits the reply from the thread quoted beneath it */
    public function __construct(private MailMimeParser $parser = new MailMimeParser) {}

    /**
     * Turns raw MIME into the pieces ingestion needs.
     *
     * @param  string  $raw  the complete original message, headers and all
     * @return ParsedEmail addresses, subject, body and attachments
     */
    public function parse(string $raw): ParsedEmail
    {
        $message = $this->parser->parse($raw, false);

        $html = $message->getHtmlContent();
        $text = $message->getTextContent();

        return new ParsedEmail(
            messageId: $this->normaliseId($message->getHeaderValue('Message-ID')),
            fromEmail: strtolower(trim((string) $message->getHeaderValue('From'))),
            fromName: $this->fromName($message),
            recipients: $this->recipients($message),
            subject: $message->getHeaderValue('Subject'),
            // Prefer what the sender wrote as plain text. Falling back to a
            // stripped version of the HTML keeps HTML-only mail readable
            // rather than blank, which some clients send exclusively.
            bodyText: $this->readableText($text, $html),
            bodyHtml: $html,
            references: $this->references($message),
            attachments: $this->attachments($message),
        );
    }

    /**
     * @return list<ParsedAttachment>
     */
    private function attachments(MimeMessage $message): array
    {
        $attachments = [];

        foreach ($message->getAllAttachmentParts() as $part) {
            $contents = $part->getContent();

            // A part with no content is nothing worth storing, and getContent()
            // returns null for one the parser couldn't decode.
            if ($contents === null || $contents === '') {
                continue;
            }

            $contentId = $this->normaliseId($part->getContentId());

            // A part is inline when it says so, and also when it carries a
            // Content-ID — that is what an HTML body refers to for an embedded
            // image, and those are almost always signature logos rather than
            // anything the sender meant to attach.
            $isInline = $part->getContentDisposition() === 'inline' || $contentId !== null;

            $attachments[] = new ParsedAttachment(
                filename: $part->getFilename() ?? 'attachment',
                mimeType: $part->getContentType(),
                contents: $contents,
                disposition: $isInline ? 'inline' : 'attachment',
                contentId: $contentId,
            );
        }

        return $attachments;
    }

    /**
     * The sender's display name, when the From header carries one.
     *
     * @return ?string null rather than the address, so a caller can fall back
     *                 deliberately instead of greeting someone by their email
     */
    private function fromName(MimeMessage $message): ?string
    {
        $from = $message->getHeader('From');

        $name = method_exists($from, 'getPersonName') ? $from?->getPersonName() : null;

        return $name !== null && trim($name) !== '' ? trim($name) : null;
    }

    /**
     * @return list<string>
     */
    private function recipients(MimeMessage $message): array
    {
        $addresses = [];

        foreach (['To', 'Cc'] as $header) {
            $parsed = $message->getHeader($header);

            if ($parsed === null || ! method_exists($parsed, 'getAddresses')) {
                continue;
            }

            foreach ($parsed->getAddresses() as $address) {
                $addresses[] = strtolower(trim($address->getEmail()));
            }
        }

        return array_values(array_unique(array_filter($addresses)));
    }

    /**
     * Ids this message claims to be a reply to, most recent first.
     *
     * In-Reply-To names the direct parent and is the strongest signal, so it
     * leads. References carries the whole ancestry, newest last, which is why
     * it's reversed — a match further up the chain is better than no match,
     * but the nearest ancestor is the better guess.
     *
     * @return list<string>
     */
    private function references(MimeMessage $message): array
    {
        // Both are IdHeaders. Note getHeaderValue() returns only the *first*
        // id of a multi-id header, so References has to be read through
        // getIds() — reading it as a string yields one id and silently loses
        // the rest of the chain.
        $ids = $this->headerIds($message, 'In-Reply-To');

        // References runs oldest to newest, so reversing it puts the nearest
        // ancestor first — after In-Reply-To, which names the direct parent
        // and is the stronger signal.
        $ids = array_merge($ids, array_reverse($this->headerIds($message, 'References')));

        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * @return list<string>
     */
    private function headerIds(MimeMessage $message, string $name): array
    {
        $header = $message->getHeader($name);

        if ($header === null || ! method_exists($header, 'getIds')) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn (string $id) => $this->normaliseId($id),
            $header->getIds(),
        )));
    }

    /** Message-IDs travel wrapped in angle brackets; store them without. */
    private function normaliseId(?string $id): ?string
    {
        $id = trim((string) $id, " \t\n\r\0\x0B<>");

        return $id === '' ? null : $id;
    }

    /**
     * The best plain-text body available, falling back to stripping the HTML
     * part when a client sent no text alternative.
     */
    private function readableText(?string $text, ?string $html): string
    {
        if ($text !== null && trim($text) !== '') {
            return $text;
        }

        if ($html === null || trim($html) === '') {
            return '';
        }

        // Deliberately crude, and only a fallback: block tags become newlines
        // so the result reads as paragraphs rather than one run-on line. The
        // original HTML is kept alongside, so nothing is lost to this.
        $spaced = preg_replace('/<(br|\/p|\/div|\/tr|\/h[1-6])[^>]*>/i', "\n", $html);

        return trim(html_entity_decode(strip_tags((string) $spaced), ENT_QUOTES | ENT_HTML5));
    }
}
