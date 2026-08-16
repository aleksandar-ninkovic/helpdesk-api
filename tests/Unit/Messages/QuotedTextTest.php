<?php

namespace Tests\Unit\Messages;

use App\Messages\QuotedText;
use PHPUnit\Framework\TestCase;

/**
 * Bodies are built inline rather than from .eml fixtures: what's under test is
 * the shape of the text, not whether the MIME parser reads real mail. Several
 * of these cases are defined by what they *omit*, which a fixture file would
 * only obscure.
 */
class QuotedTextTest extends TestCase
{
    private QuotedText $trimmer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->trimmer = new QuotedText;
    }

    public function test_a_reply_above_a_quote_is_split(): void
    {
        $body = implode("\n", [
            "Still nothing, I'm afraid. I checked spam again too.",
            '',
            '> Have you tried a password reset?',
            '> Let us know either way.',
        ]);

        $result = $this->trimmer->split($body);

        $this->assertSame("Still nothing, I'm afraid. I checked spam again too.", $result['visible']);
        $this->assertStringContainsString('Have you tried a password reset?', $result['quoted']);
    }

    public function test_the_attribution_line_goes_with_the_quote(): void
    {
        $body = implode("\n", [
            'Confirmed, that fixed it.',
            '',
            'On Mon, 16 Aug 2026 at 10:02, Support <support@acme.test> wrote:',
            '> Could you try again now?',
        ]);

        $result = $this->trimmer->split($body);

        // Left behind, the attribution reads as though the customer wrote it.
        $this->assertSame('Confirmed, that fixed it.', $result['visible']);
        $this->assertStringContainsString('wrote:', $result['quoted']);
    }

    public function test_an_attribution_wrapped_across_lines_is_still_caught(): void
    {
        $body = implode("\n", [
            'Thanks.',
            '',
            'On Mon, 16 Aug 2026 at 10:02, Acme Support',
            '<support@acme.test> wrote:',
            '> Anything else we can help with?',
        ]);

        $result = $this->trimmer->split($body);

        $this->assertSame('Thanks.', $result['visible']);
        $this->assertStringStartsWith('On Mon', $result['quoted']);
    }

    public function test_an_interleaved_reply_is_never_trimmed(): void
    {
        // The case that decides the whole design. Answering point by point
        // leaves real text below quoted text; trimming the first quote block
        // would hide answers the customer expects us to have read.
        $body = implode("\n", [
            '> Did the reset email arrive?',
            'No, nothing at all.',
            '',
            '> Which address did you use?',
            'The gmail one.',
        ]);

        $result = $this->trimmer->split($body);

        $this->assertSame($body, $result['visible']);
        $this->assertNull($result['quoted']);
    }

    public function test_a_message_that_is_only_a_quote_is_left_whole(): void
    {
        $body = implode("\n", [
            '> Could you try again now?',
            '> Thanks.',
        ]);

        $result = $this->trimmer->split($body);

        // Trimming this to nothing would render an empty bubble, which is
        // worse than showing the quote.
        $this->assertSame($body, $result['visible']);
        $this->assertNull($result['quoted']);
    }

    public function test_a_message_with_no_quote_is_untouched(): void
    {
        $body = "I asked for a reset three times and nothing arrived.\n\nThanks,\nAna";

        $result = $this->trimmer->split($body);

        $this->assertSame($body, $result['visible']);
        $this->assertNull($result['quoted']);
    }

    public function test_an_outlook_separator_trims_an_unquoted_tail(): void
    {
        // Outlook reproduces the previous message without '>' markers, so the
        // marker detector finds nothing and the separator has to carry it.
        $body = implode("\n", [
            'Sorted now, thank you.',
            '',
            '-----Original Message-----',
            'From: Support <support@acme.test>',
            'Sent: 16 August 2026 10:02',
            '',
            'Could you try again now?',
        ]);

        $result = $this->trimmer->split($body);

        $this->assertSame('Sorted now, thank you.', $result['visible']);
        $this->assertStringContainsString('From: Support', $result['quoted']);
    }

    public function test_a_rule_of_underscores_separates_too(): void
    {
        $body = implode("\n", [
            'That worked.',
            '',
            '________________________________',
            'From: Support <support@acme.test>',
            'Could you try again now?',
        ]);

        $result = $this->trimmer->split($body);

        $this->assertSame('That worked.', $result['visible']);
        $this->assertStringContainsString('From: Support', $result['quoted']);
    }

    public function test_nested_quotes_are_taken_as_one_block(): void
    {
        $body = implode("\n", [
            'Still broken.',
            '',
            '> > Did it work?',
            '> Not yet.',
        ]);

        $result = $this->trimmer->split($body);

        $this->assertSame('Still broken.', $result['visible']);
        $this->assertStringContainsString('> > Did it work?', $result['quoted']);
    }

    public function test_trailing_blank_lines_do_not_defeat_detection(): void
    {
        $body = "Thanks!\n\n> Anything else?\n\n\n";

        $result = $this->trimmer->split($body);

        $this->assertSame('Thanks!', $result['visible']);
        $this->assertStringContainsString('Anything else?', $result['quoted']);
    }

    public function test_multibyte_text_survives_the_split(): void
    {
        // Offsets in bytes and offsets in characters disagree the moment
        // anything non-ASCII appears, so the split works on lines instead.
        $body = implode("\n", [
            'Hvala — riješeno je.',
            '',
            '> Je li stiglo?',
        ]);

        $result = $this->trimmer->split($body);

        $this->assertSame('Hvala — riješeno je.', $result['visible']);
        $this->assertSame('> Je li stiglo?', $result['quoted']);
    }

    public function test_crlf_line_endings_are_handled(): void
    {
        $body = "Thanks!\r\n\r\n> Anything else?";

        $result = $this->trimmer->split($body);

        $this->assertSame('Thanks!', $result['visible']);
        $this->assertSame('> Anything else?', $result['quoted']);
    }
}
