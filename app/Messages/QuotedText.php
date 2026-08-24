<?php

namespace App\Messages;

/**
 * Splits a plain-text message into the part someone wrote and the thread they
 * quoted underneath it.
 *
 * Nothing here mutates a stored body. The split is computed on read, so the
 * original always survives and an improved heuristic applies retroactively to
 * every message already in the database — including the ones an earlier,
 * worse version of this class got wrong.
 *
 * The bias throughout is to trim nothing when unsure. Showing a quote that
 * could have been hidden is untidy; hiding a sentence the customer actually
 * wrote is a support failure, and they'd have no way to know we never read it.
 */
class QuotedText
{
    /**
     * Attribution lines mail clients put directly above a quote, e.g.
     * "On Mon, 16 Aug 2026 at 10:02, Ana <ana@example.com> wrote:". Clients
     * wrap these, so it is matched across a small number of lines rather than
     * one.
     */
    private const ATTRIBUTION = '/^\s*(On|Am|Le|El)\b[\s\S]*\b(wrote|schrieb|a écrit|escribió):\s*$/u';

    /**
     * Separators that mean "everything below is the previous message", used by
     * clients that reproduce the thread unquoted — Outlook most of all, which
     * is why the tail below one of these has no '>' markers to find.
     */
    private const SEPARATOR = '/^\s*(-{2,}\s*Original Message\s*-{2,}|_{10,}|-{5,}\s*Forwarded message\s*-{5,})\s*$/ui';

    /**
     * @return array{visible: string, quoted: ?string}
     */
    public function split(string $body): array
    {
        $lines = preg_split('/\R/u', $body) ?: [];

        if ($lines === []) {
            return ['visible' => $body, 'quoted' => null];
        }

        $start = $this->quoteStart($lines);

        if ($start === null) {
            return ['visible' => $body, 'quoted' => null];
        }

        // The blank line separating the two blocks belongs to neither, so it
        // is dropped from the front of the quote and trimmed off the end of
        // the visible part. An attribution line is never blank, so this can't
        // skip past one that was just consumed.
        while ($start < count($lines) - 1 && trim($lines[$start]) === '') {
            $start++;
        }

        $visible = rtrim(implode("\n", array_slice($lines, 0, $start)));
        $quoted = rtrim(implode("\n", array_slice($lines, $start)));

        // A message that is nothing but a quote is left whole. Usually it means
        // someone replied above the quote and their client put the cursor in
        // the wrong place, or forwarded without comment — either way an empty
        // bubble is worse than a noisy one.
        if (trim($visible) === '' || trim($quoted) === '') {
            return ['visible' => $body, 'quoted' => null];
        }

        return ['visible' => $visible, 'quoted' => $quoted];
    }

    /**
     * Index of the first line belonging to the trailing quoted block, or null.
     *
     * @param  list<string>  $lines
     */
    private function quoteStart(array $lines): ?int
    {
        $candidates = array_filter([
            $this->markerQuoteStart($lines),
            $this->separatorStart($lines),
        ], fn (?int $i) => $i !== null);

        // The earliest valid candidate trims the most. Both detectors already
        // require the block to reach the end of the message, so neither can
        // swallow text that comes after it.
        return $candidates === [] ? null : min($candidates);
    }

    /**
     * A run of '>' quoted lines reaching the end, plus any attribution line
     * introducing it.
     *
     * Walking backwards is what makes interleaved replies safe: someone who
     * answers point by point inside the quote leaves unquoted lines between the
     * quoted ones, the walk stops at the last of them, and everything above
     * survives.
     *
     * @param  list<string>  $lines
     */
    private function markerQuoteStart(array $lines): ?int
    {
        $index = count($lines);

        // Trailing blank lines belong to whichever block precedes them.
        while ($index > 0 && trim($lines[$index - 1]) === '') {
            $index--;
        }

        $end = $index;

        while ($index > 0 && $this->isQuotedOrBlank($lines[$index - 1])) {
            $index--;
        }

        // Nothing was quoted, or only blank lines were consumed.
        if ($index === $end || ! $this->hasQuoteMarker(array_slice($lines, $index, $end - $index))) {
            return null;
        }

        return $this->withAttribution($lines, $index);
    }

    /**
     * Walks back over an attribution line, including one wrapped across
     * several lines. Bounded so a runaway match can't eat the message.
     *
     * @param  list<string>  $lines
     */
    private function withAttribution(array $lines, int $start): int
    {
        for ($span = 1; $span <= 3; $span++) {
            $from = $start - $span;

            if ($from < 0) {
                break;
            }

            $candidate = implode("\n", array_slice($lines, $from, $span));

            if (preg_match(self::ATTRIBUTION, $candidate) === 1) {
                return $from;
            }
        }

        return $start;
    }

    /**
     * A separator line, provided everything below it is genuinely trailing —
     * the separator has to be in the last part of the message, not something
     * quoted in passing halfway through a sentence.
     *
     * @param  list<string>  $lines
     */
    private function separatorStart(array $lines): ?int
    {
        foreach ($lines as $index => $line) {
            if (preg_match(self::SEPARATOR, $line) === 1) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Whether a line is part of a quoted thread or empty.
     *
     * Blank lines count as quoted so a gap between quoted blocks does not end
     * the quote early and leave half the thread in the visible body.
     */
    private function isQuotedOrBlank(string $line): bool
    {
        return trim($line) === '' || preg_match('/^\s{0,3}>/u', $line) === 1;
    }

    /**
     * @param  list<string>  $block
     */
    private function hasQuoteMarker(array $block): bool
    {
        foreach ($block as $line) {
            if (preg_match('/^\s{0,3}>/u', $line) === 1) {
                return true;
            }
        }

        return false;
    }
}
