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
 */
class ReplyAddress
{
    /** Kept short because it ends up visible in a From line. */
    private const PREFIX = 'c';

    public static function for(Inbox $inbox, Conversation $conversation): string
    {
        [$local, $domain] = explode('@', $inbox->address, 2);

        return sprintf('%s+%s%d@%s', $local, self::PREFIX, $conversation->getKey(), $domain);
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
}
