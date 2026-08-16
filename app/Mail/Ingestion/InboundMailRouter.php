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
