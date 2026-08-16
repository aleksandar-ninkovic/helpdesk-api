<?php

namespace App\Jobs;

use App\Actions\RecordMessage;
use App\Mail\Ingestion\ConversationThreader;
use App\Mail\Ingestion\EmailParser;
use App\Mail\Ingestion\InboundMailRouter;
use App\Models\Contact;
use App\Models\InboundEmail;
use App\Models\Message;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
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

    public function __construct(public InboundEmail $inbound) {}

    public function handle(
        EmailParser $parser,
        InboundMailRouter $router,
        ConversationThreader $threader,
        TenantContext $context,
        RecordMessage $record,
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

        $context->runFor($tenant, function () use ($email, $inbox, $threader, $record) {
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
            );
        });

        if ($this->inbound->fresh()->status !== InboundEmail::STATUS_DUPLICATE) {
            $this->inbound->markProcessed($tenant);
        }
    }

    private function alreadyRecorded(string $messageId): bool
    {
        return Message::query()->where('source_message_id', $messageId)->exists();
    }
}
