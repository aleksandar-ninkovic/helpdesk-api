<?php

namespace App\Mail\Ingestion;

use App\Models\Inbox;

/**
 * Works out which tenant an email belongs to.
 *
 * A provider posts every message to one URL and knows nothing about tenant
 * subdomains, so the recipient address is the only routing information there
 * is. `inboxes.address` is unique per tenant, which makes it the key.
 *
 * This is the one place in the application that deliberately queries across
 * tenants, and it has to: finding the tenant is the entire job, so there is no
 * context to scope by yet. It uses the named escape hatch rather than relying
 * on TenantScope happening not to filter when no tenant is set — that would be
 * correct today and silently wrong the moment this ran with a context already
 * in place.
 */
class InboundMailRouter
{
    /**
     * The inbox this email was addressed to, or null if none of its recipients
     * match one. A message can be addressed to several places; the first
     * recognised one wins.
     */
    public function route(ParsedEmail $email): ?Inbox
    {
        if ($email->recipients === []) {
            return null;
        }

        // A reply-domain address names its inbox outright, so it is tried
        // first — on that domain the local part is ours, not a mailbox anyone
        // owns, and matching it against inboxes.address would find nothing.
        return $this->byReplyDomain($email) ?? $this->byInboxAddress($email);
    }

    /**
     * An address on the configured reply domain, e.g. in3+c5@reply.example.net.
     *
     * The inbox id is carried explicitly because inboxes.address is unique per
     * tenant rather than globally: on one shared domain every tenant's
     * "support" would be the same string, and the local part could not say
     * whose it was. Resolving the inbox here keeps the tenant derived from
     * something we issued, so a guessed conversation tag is still checked
     * against that tenant downstream.
     */
    private function byReplyDomain(ParsedEmail $email): ?Inbox
    {
        $ids = [];

        foreach ($email->recipients as $recipient) {
            if (! ReplyAddress::isOnReplyDomain($recipient)) {
                continue;
            }

            $id = ReplyAddress::inboxId($recipient);

            if ($id !== null) {
                $ids[] = $id;
            }
        }

        if ($ids === []) {
            return null;
        }

        return Inbox::acrossAllTenants()
            ->whereIn('id', $ids)
            ->with('tenant')
            ->first();
    }

    /**
     * The inbox's own address, tagged or not, e.g. support+c5@acme.test.
     *
     * Still tried when a reply domain is configured, because addresses issued
     * before it was set are sitting in people's mailboxes and have to keep
     * arriving somewhere.
     */
    private function byInboxAddress(ParsedEmail $email): ?Inbox
    {
        // Recipients may be tagged with a conversation (support+c5@…), so
        // match on the address with any tag removed. The tag itself is read
        // later by the threader, from the same untouched recipient list.
        $addresses = array_map(ReplyAddress::untag(...), $email->recipients);

        return Inbox::acrossAllTenants()
            ->whereIn('address', $addresses)
            ->with('tenant')
            ->first();
    }
}
