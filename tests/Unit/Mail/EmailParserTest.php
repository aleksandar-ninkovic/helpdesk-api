<?php

namespace Tests\Unit\Mail;

use App\Mail\Ingestion\EmailParser;
use PHPUnit\Framework\TestCase;

/**
 * The parser's own decisions, separately from the pipeline around it.
 *
 * Everything here is a choice this code makes about raw MIME: which ids count
 * as ancestry and in what order, which addresses count as recipients, what a
 * part is. The feature tests show mail ending up in the right conversation;
 * these pin why, so a change to one of the rules fails here by name rather
 * than as a misthreaded conversation somewhere downstream.
 *
 * Inputs are built inline: what is under test is the shape of a header, not
 * how realistic the whole message is, and the fixtures cover realism.
 */
class EmailParserTest extends TestCase
{
    public function test_every_id_in_references_is_kept_not_just_the_first(): void
    {
        // A References header is one header holding several ids. Reading it
        // as a string returns only the first, which silently loses the rest
        // of the chain: the trap this test exists for.
        $email = $this->parse([
            'References: <first@x> <second@x> <third@x>',
        ]);

        $this->assertSame(['third@x', 'second@x', 'first@x'], $email->references);
    }

    public function test_the_direct_parent_comes_first_then_the_nearest_ancestors(): void
    {
        // The threader takes the first id it recognises, so the order is the
        // order of trust: In-Reply-To names the parent outright, and
        // References runs oldest to newest, so it is read backwards.
        $email = $this->parse([
            'In-Reply-To: <parent@x>',
            'References: <root@x> <middle@x> <parent@x>',
        ]);

        $this->assertSame(['parent@x', 'middle@x', 'root@x'], $email->references);
    }

    public function test_ids_lose_their_angle_brackets_and_a_missing_message_id_is_null(): void
    {
        $this->assertSame('abc@x', $this->parse(['Message-ID: <abc@x>'])->messageId);
        $this->assertNull($this->parse([], messageId: false)->messageId);
    }

    public function test_recipients_come_from_to_and_cc_lowercased_and_once_each(): void
    {
        // Cc counts because a customer who copies the support address is
        // writing to it, and case because routing compares addresses exactly.
        $email = $this->parse([
            'To: Planwise Support <SUPPORT@acme.test>, someone@else.test',
            'Cc: billing@acme.test, support@acme.test',
        ], to: false);

        $this->assertSame(
            ['support@acme.test', 'someone@else.test', 'billing@acme.test'],
            $email->recipients,
        );
    }

    public function test_the_sender_is_decoded_and_the_address_lowercased(): void
    {
        $email = $this->parse(['From: =?UTF-8?Q?Ana_Petrovi=C4=87?= <Ana@Example.COM>'], from: false);

        $this->assertSame('Ana Petrović', $email->fromName);
        $this->assertSame('ana@example.com', $email->fromEmail);
    }

    public function test_a_sender_without_a_display_name_has_no_name(): void
    {
        $email = $this->parse(['From: ana@example.com'], from: false);

        $this->assertNull($email->fromName);
    }

    public function test_plain_text_is_preferred_when_both_versions_are_sent(): void
    {
        $email = $this->parse([
            'Content-Type: multipart/alternative; boundary="b"',
        ], body: implode("\r\n", [
            '--b',
            'Content-Type: text/plain; charset=utf-8',
            '',
            'What the sender typed.',
            '--b',
            'Content-Type: text/html; charset=utf-8',
            '',
            '<p>What their client <b>rendered</b>.</p>',
            '--b--',
        ]), plain: false);

        $this->assertSame('What the sender typed.', trim($email->bodyText));
        $this->assertStringContainsString('<b>rendered</b>', $email->bodyHtml);
    }

    public function test_html_only_mail_becomes_paragraphs_of_text_with_entities_decoded(): void
    {
        $email = $this->parse(
            ['Content-Type: text/html; charset=utf-8'],
            body: '<p>Invoice &amp; receipt</p><p>Second<br>line</p>',
            plain: false,
        );

        $this->assertSame("Invoice & receipt\nSecond\nline", $email->bodyText);
    }

    public function test_a_part_with_a_content_id_is_inline_whatever_its_disposition_says(): void
    {
        // An HTML body refers to embedded images by Content-ID, and those are
        // nearly always signature logos. Some clients still label them
        // "attachment", so the Content-ID is what decides.
        $email = $this->parse([
            'Content-Type: multipart/mixed; boundary="b"',
        ], body: implode("\r\n", [
            '--b',
            'Content-Type: text/plain',
            '',
            'See attached.',
            '--b',
            'Content-Type: image/png; name="logo.png"',
            'Content-Disposition: attachment; filename="logo.png"',
            'Content-ID: <logo@x>',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode('not really a png'),
            '--b',
            'Content-Type: application/pdf; name="invoice.pdf"',
            'Content-Disposition: attachment; filename="invoice.pdf"',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode('%PDF-1.4 not really a pdf'),
            '--b--',
        ]), plain: false);

        $this->assertCount(2, $email->attachments);
        [$logo, $invoice] = $email->attachments;

        $this->assertSame(['inline', 'logo@x'], [$logo->disposition, $logo->contentId]);
        $this->assertSame(['attachment', null], [$invoice->disposition, $invoice->contentId]);
        $this->assertSame('invoice.pdf', $invoice->filename);
        $this->assertSame('%PDF-1.4 not really a pdf', $invoice->contents);
    }

    public function test_an_empty_part_is_not_an_attachment(): void
    {
        $email = $this->parse([
            'Content-Type: multipart/mixed; boundary="b"',
        ], body: implode("\r\n", [
            '--b',
            'Content-Type: text/plain',
            '',
            'Nothing attached, really.',
            '--b',
            'Content-Type: application/octet-stream; name="empty.bin"',
            'Content-Disposition: attachment; filename="empty.bin"',
            '',
            '',
            '--b--',
        ]), plain: false);

        $this->assertSame([], $email->attachments);
    }

    /**
     * Builds a minimal valid email around the headers under test.
     *
     * @param  list<string>  $headers
     */
    private function parse(
        array $headers,
        string $body = 'Hello.',
        bool $from = true,
        bool $to = true,
        bool $messageId = true,
        bool $plain = true,
    ) {
        $raw = implode("\r\n", array_filter([
            $from ? 'From: Customer <customer@example.com>' : null,
            $to ? 'To: support@acme.test' : null,
            'Subject: Test',
            $messageId && ! $this->has($headers, 'Message-ID') ? 'Message-ID: <default@x>' : null,
            'MIME-Version: 1.0',
            $plain ? 'Content-Type: text/plain; charset=utf-8' : null,
            ...$headers,
            '',
            $body,
        ], fn ($line) => $line !== null));

        return (new EmailParser)->parse($raw);
    }

    private function has(array $headers, string $name): bool
    {
        foreach ($headers as $header) {
            if (str_starts_with(strtolower($header), strtolower($name).':')) {
                return true;
            }
        }

        return false;
    }
}
