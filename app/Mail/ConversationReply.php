<?php

namespace App\Mail;

use App\Mail\Ingestion\ReplyAddress;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;

/**
 * An agent's reply, as the contact receives it.
 *
 * The headers are the substance here, not the body. They're what makes the
 * conversation hold together in the contact's mail client, and what makes
 * their reply findable when it comes back.
 */
class ConversationReply extends Mailable
{
    use Queueable, SerializesModels;

    /** @param  Message  $message  the reply being sent; its conversation supplies the threading */
    public function __construct(
        public Conversation $conversation,
        public Message $message,
        /** Ours, already stored on the message so an inbound reply can match it. */
        public string $messageId,
        /** The contact's last message, so their client nests our reply under it. */
        public ?string $inReplyTo,
    ) {}

    /**
     * Who the reply is from and to, and what it is called.
     *
     * The From is the inbox's address, so a customer replies to the desk
     * rather than to the agent who happened to answer.
     */
    public function envelope(): Envelope
    {
        $inbox = $this->conversation->inbox;

        return new Envelope(
            // From the inbox, so it reads as coming from the team rather than
            // from whichever agent happened to pick it up.
            from: new Address($inbox->address, $inbox->name),
            // But replies come back tagged, so we know the conversation without
            // depending on the contact's client preserving headers.
            replyTo: [new Address(ReplyAddress::for($inbox, $this->conversation))],
            subject: $this->threadSubject(),
        );
    }

    /** The body. Plain text only today — agent replies carry no HTML. */
    public function content(): Content
    {
        return new Content(
            text: 'mail.conversation-reply',
            with: ['body' => $this->message->body_text],
        );
    }

    /**
     * The threading headers, which are what make a reply land in the customer's
     * existing thread rather than starting a new one.
     *
     * In-Reply-To and References go through the arbitrary-header map: Laravel's
     * Headers object has no field for them, and setting a property that does
     * not exist fails silently — a test asserted on one and passed while the
     * header was never rendered at all.
     */
    public function headers(): Headers
    {
        return new Headers(
            messageId: $this->messageId,
            // References carries the same id as In-Reply-To here rather than
            // the whole ancestry: clients thread on either, and the full chain
            // would mean loading every message just to build a header.
            references: array_filter([$this->inReplyTo]),
            // In-Reply-To has no field on the Headers DTO, so it goes through
            // the arbitrary-header map. Worth the awkwardness: it names the
            // direct parent, which is the signal our own parser reads first —
            // sending mail we couldn't thread ourselves would be odd.
            text: $this->inReplyTo === null ? [] : ['In-Reply-To' => "<{$this->inReplyTo}>"],
        );
    }

    /**
     * Files the agent attached, carried out with the reply.
     *
     * Streamed from storage rather than read into memory: several files near
     * the size limit would otherwise be held in full, in a queue worker, at
     * the same time as whatever else it is running.
     *
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        return $this->message->attachments
            ->reject->isInline()
            ->map(fn ($file) => Attachment::fromStorageDisk($file->disk, $file->path)
                ->as($file->filename)
                ->withMime($file->mime_type ?? 'application/octet-stream'))
            ->values()
            ->all();
    }

    /**
     * Prefixed once, not once per reply — "Re: Re: Re:" is what happens when
     * every party adds their own.
     */
    private function threadSubject(): string
    {
        $subject = $this->conversation->subject ?? __('helpdesk.mail.default_subject');

        return str_starts_with(strtolower($subject), 're:') ? $subject : "Re: {$subject}";
    }
}
