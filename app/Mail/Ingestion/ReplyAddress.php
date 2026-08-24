<?php

namespace App\Mail\Ingestion;

use App\Models\Conversation;
use App\Models\Inbox;

/**
 * The Reply-To we put on outbound mail, and the reading of it when a reply
 * comes back.
 *
 * Threading on In-Reply-To and References works until a mail client mangles
 * them, which some do. Tagging the address we ask people to reply to states
 * the conversation outright: support+c5@acme.test can only mean conversation 5.
 * Providers deliver a plussed address to the same mailbox, so this needs no
 * extra configuration.
 *
 * It supplements header matching rather than replacing it — a tag is absent
 * when someone writes in fresh, and headers are absent when a client strips
 * them, so each covers the other's blind spot.
 *
 * Both building and parsing live here so the two directions can't drift into
 * disagreeing about the format.
 *
 * ## Two forms, and why
 *
 * Where a reply comes back to is a separate question from what address mail
 * appears to come *from*. Sending as a tenant's own domain needs their DNS —
 * SPF, DKIM, and alignment with whatever DMARC policy they publish — whereas
 * receiving a reply only needs an address that reaches us. Tying the two
 * together would mean that changing how mail is sent silently invalidates
 * every reply address already sitting in someone's inbox.
 *
 * So the reply domain is configuration:
 *
 *   unset  — support+c5@acme.test        the inbox's own domain
 *   set    — in3+c5@reply.example.net    one domain for every tenant
 *
 * The second form carries the inbox id because `inboxes.address` is unique
 * only *per tenant*: on a shared domain every tenant's "support" would collide,
 * and the local part alone could not say whose it was. Carrying the id keeps
 * the tenant derived from the inbox, so a guessed conversation tag still can't
 * reach across tenants — the threader checks it against the resolved tenant
 * exactly as before.
 *
 * Both forms are always understood on the way in, so addresses issued under
 * one setting keep working after it changes.
 */
class ReplyAddress
{
    /** Kept short because it ends up visible in a From line. */
    private const PREFIX = 'c';

    /** Marks the inbox id in the shared-domain form. */
    private const INBOX_PREFIX = 'in';

    /**
     * The tagged reply address for a conversation, e.g. support+c5@acme.test.
     *
     * Belt to the headers' braces: it states the conversation outright, so a
     * client that mangles In-Reply-To still threads correctly.
     */
    public static function for(Inbox $inbox, Conversation $conversation): string
    {
        $replyDomain = self::replyDomain();

        if ($replyDomain !== null) {
            return sprintf(
                '%s%d+%s%d@%s',
                self::INBOX_PREFIX,
                $inbox->getKey(),
                self::PREFIX,
                $conversation->getKey(),
                $replyDomain,
            );
        }

        [$local, $domain] = explode('@', $inbox->address, 2);

        return sprintf('%s+%s%d@%s', $local, self::PREFIX, $conversation->getKey(), $domain);
    }

    /** The shared reply domain, or null when replies come back to the inbox. */
    public static function replyDomain(): ?string
    {
        $domain = config('mail_ingestion.reply_domain');

        return is_string($domain) && trim($domain) !== '' ? strtolower(trim($domain)) : null;
    }

    /** Whether this address is on the shared reply domain. */
    public static function isOnReplyDomain(string $address): bool
    {
        $replyDomain = self::replyDomain();

        if ($replyDomain === null) {
            return false;
        }

        [, $domain] = array_pad(explode('@', strtolower($address), 2), 2, '');

        return $domain === $replyDomain;
    }

    /**
     * The address with any tag removed, which is what matches an inbox.
     * Untagged addresses pass through unchanged.
     */
    public static function untag(string $address): string
    {
        [$local, $domain] = array_pad(explode('@', $address, 2), 2, '');

        if ($domain === '') {
            return $address;
        }

        $plus = strpos($local, '+');

        return $plus === false ? $address : substr($local, 0, $plus).'@'.$domain;
    }

    /**
     * The conversation id a tagged address names, or null.
     *
     * Deliberately forgiving: anything that isn't recognisably our tag returns
     * null and the caller falls back to headers. A plus address is something
     * people also use for their own filtering, so an unfamiliar tag is not an
     * error.
     */
    public static function conversationId(string $address): ?int
    {
        [$local] = array_pad(explode('@', $address, 2), 2, '');

        if (preg_match('/\+'.self::PREFIX.'(\d+)$/', $local, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    /**
     * The inbox id a shared-domain address names, or null.
     *
     * Only meaningful on the reply domain. Read anywhere else it would be a
     * stranger's local part that happens to start with "in", which is why the
     * router checks the domain first.
     */
    public static function inboxId(string $address): ?int
    {
        [$local] = array_pad(explode('@', strtolower($address), 2), 2, '');

        if (preg_match('/^'.self::INBOX_PREFIX.'(\d+)(?:\+|$)/', $local, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }
}
