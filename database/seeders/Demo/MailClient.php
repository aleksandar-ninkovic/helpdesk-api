<?php

namespace Database\Seeders\Demo;

use App\Mail\Ingestion\ReplyAddress;
use App\Models\Conversation;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Adds to a demo email what the customer's mail client would have added when
 * sending it.
 *
 * The .eml files hold what a customer wrote. Some of what a real email
 * carries depends on when it is sent and on what it answers, so it can only be
 * filled in at that moment:
 *
 *  - Date, set to now (which during seeding is the step's moment).
 *  - When it answers a conversation: In-Reply-To and References naming the
 *    messages in it, and, if the last of them came from an agent, the tagged
 *    reply address that agent's email carried. Those are what threading keys
 *    on, and an agent's Message-ID only exists once the reply was sent.
 *  - {{replied_to_date}} in a quoted reply, as the client would print it.
 *
 * X-Demo-* headers are instructions to the demo tooling and are removed.
 */
final class MailClient
{
    /**
     * @param  ?Conversation  $answering  the conversation this email replies
     *                                    to; read inside its tenant
     */
    public static function send(string $raw, ?Conversation $answering = null): string
    {
        $headers = ['Date' => CarbonImmutable::now()->toRfc2822String()];
        $replacements = [];

        if ($answering !== null) {
            $chain = $answering->messages()->whereNotNull('source_message_id')->oldest('id')->get();
            $last = $chain->last();

            if ($last !== null) {
                $headers['In-Reply-To'] = "<{$last->source_message_id}>";
                $headers['References'] = $chain->map(fn ($m) => "<{$m->source_message_id}>")->implode(' ');

                if ($last->author instanceof User) {
                    $headers['To'] = ReplyAddress::for($answering->inbox, $answering);
                }

                // In local time, as the customer's client would print it; the
                // tenant's timezone stands in for the customer's.
                $replacements['{{replied_to_date}}'] = $last->created_at
                    ->setTimezone($answering->tenant->timezone)
                    ->format('D, j M Y \a\t H:i');
            }
        }

        return strtr(self::withHeaders($raw, $headers), $replacements);
    }

    /**
     * The value of a header in raw MIME, without parsing the message.
     */
    public static function header(string $raw, string $name): ?string
    {
        [$head] = preg_split('/\r?\n\r?\n/', $raw, 2);

        return preg_match('/^'.preg_quote($name, '/').':\s*(.+)$/mi', $head, $m) === 1 ? trim($m[1]) : null;
    }

    /**
     * The Message-ID without its angle brackets.
     */
    public static function messageId(string $raw): ?string
    {
        return trim((string) self::header($raw, 'Message-ID'), '<> ') ?: null;
    }

    /**
     * Replaces or adds headers at the top of the header block, and drops the
     * demo's own.
     */
    private static function withHeaders(string $raw, array $headers): string
    {
        [$head, $body] = preg_split('/\r?\n\r?\n/', $raw, 2) + [1 => ''];

        foreach ([...array_keys($headers), 'X-Demo-[A-Za-z-]+'] as $name) {
            $pattern = str_starts_with($name, 'X-Demo-') ? $name : preg_quote($name, '/');
            $head = preg_replace('/^'.$pattern.':.*(\r?\n[ \t].*)*\r?\n?/mi', '', $head);
        }

        $added = collect($headers)->map(fn ($value, $name) => "{$name}: {$value}")->implode("\n");

        return $added."\n".rtrim($head)."\n\n".$body;
    }
}
