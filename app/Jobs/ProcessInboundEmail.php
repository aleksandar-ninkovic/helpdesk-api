<?php

namespace App\Jobs;

use App\Actions\RecordMessage;
use App\Attachments\AttachmentStore;
use App\Mail\Ingestion\ConversationThreader;
use App\Mail\Ingestion\EmailParser;
use App\Mail\Ingestion\InboundMailRouter;
use App\Mail\Ingestion\ParsedEmail;
use App\Models\Contact;
use App\Models\InboundEmail;
use App\Models\Message;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Turns a stored raw email into a message on a conversation.
 *
 * Everything expensive or fallible happens here rather than in the request, so
 * the endpoint can answer a provider immediately and a parse failure leaves the
 * original intact to retry from.
 *
 * Note this job is dispatched *before* the tenant is known — routing is its
 * first real task — so unlike every other job it can't rely on QueueTenancy
 * having restored a context from the payload. It sets one itself, once it has
 * something to set.
 */
class ProcessInboundEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * @param  int  $inboundEmailId  an id rather than the model, so the payload
     *                               stays small and cannot go stale in the queue
     */
    public function __construct(public InboundEmail $inbound) {}

    /**
     * Turns one stored raw email into a message on a conversation.
     *
     * Parses the MIME, routes it to an inbox, resolves that inbox's tenant,
     * threads it onto an existing conversation or starts one, stores any
     * attachments, and records the message.
     *
     * Failure is recorded on the row rather than only thrown: mail that cannot
     * be routed is kept for someone to look at, since redelivering it would
     * produce the same answer.
     */
    public function handle(
        EmailParser $parser,
        InboundMailRouter $router,
        ConversationThreader $threader,
        TenantContext $context,
        RecordMessage $record,
        AttachmentStore $attachments,
    ): void {
        try {
            $email = $parser->parse($this->inbound->raw);
        } catch (Throwable $e) {
            $this->inbound->markFailed('Could not parse: '.$e->getMessage());

            return;
        }

        $inbox = $router->route($email);

        if ($inbox === null) {
            // Nobody to deliver it to. Recorded rather than discarded, so a
            // misconfigured address is diagnosable, but never retried —
            // retrying can't make an unknown recipient known.
            $this->inbound->markUnroutable(
                'No inbox matches: '.(implode(', ', $email->recipients) ?: '(no recipients)')
            );

            return;
        }

        $tenant = $inbox->tenant;

        $context->runFor($tenant, function () use ($email, $inbox, $threader, $record, $attachments) {
            // Redelivery is normal for mail providers, so arriving twice must
            // be a no-op rather than a second conversation. Checked inside the
            // tenant so the uniqueness that matters is per-tenant.
            if ($email->messageId !== null && $this->alreadyRecorded($email->messageId)) {
                $this->inbound->update(['status' => InboundEmail::STATUS_DUPLICATE]);

                return;
            }

            $contact = Contact::firstOrCreate(
                ['email' => $email->fromEmail],
                ['name' => $email->fromName],
            );

            $conversation = $threader->resolve($email, $inbox, $contact);

            $record(
                conversation: $conversation,
                author: $contact,
                body: $email->bodyText,
                sourceMessageId: $email->messageId,
                channelMetadata: $email->channelMetadata(),
                bodyHtml: $email->bodyHtml,
                // Stored before the event goes out, so nothing downstream can
                // observe a message whose files haven't arrived yet.
                then: fn (Message $message) => $this->storeAttachments($attachments, $message, $email),
            );
        });

        if ($this->inbound->fresh()->status !== InboundEmail::STATUS_DUPLICATE) {
            $this->inbound->markProcessed($tenant);
        }
    }

    /**
     * Files are stored after the message exists, and a failure on one is not
     * allowed to lose the rest of the mail.
     *
     * An oversized or unwritable attachment is recorded against the inbound
     * row and skipped. Throwing instead would retry the whole email — which
     * cannot make the file smaller, and would re-record the message text if
     * the dedupe check ever missed.
     */
    private function storeAttachments(AttachmentStore $store, Message $message, ParsedEmail $email): void
    {
        foreach ($email->attachments as $attachment) {
            try {
                $store->store(
                    message: $message,
                    contents: $attachment->contents,
                    filename: $attachment->filename,
                    mimeType: $attachment->mimeType,
                    disposition: $attachment->disposition,
                    contentId: $attachment->contentId,
                );
            } catch (Throwable $e) {
                Log::warning('Skipped an inbound attachment', [
                    'inbound_email_id' => $this->inbound->id,
                    'message_id' => $message->getKey(),
                    // Never the filename or the bytes: this line ends up in a
                    // log file, which is a store like any other.
                    'reason' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Whether this Message-ID has already been turned into a message.
     *
     * A provider redelivering a webhook must not notify everyone twice, and
     * the header is the only stable identity an email carries.
     */
    private function alreadyRecorded(string $messageId): bool
    {
        return Message::query()->where('source_message_id', $messageId)->exists();
    }
}
