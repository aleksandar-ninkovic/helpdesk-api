<?php

namespace Tests\Unit\Mail;

use App\Mail\Ingestion\ReplyAddress;
use PHPUnit\Framework\TestCase;

/**
 * Reading our tags back out of an address.
 *
 * Every address handed to these comes off an email someone else wrote, so
 * they have to be strict about what counts as our tag and forgiving about
 * everything else: a near miss must read as "no tag" rather than as some
 * other conversation. Issuing addresses depends on configuration and is
 * covered with the feature tests; this is the half that is pure parsing.
 */
class ReplyAddressTest extends TestCase
{
    public function test_a_tagged_address_names_its_conversation(): void
    {
        $this->assertSame(42, ReplyAddress::conversationId('support+c42@acme.test'));
        $this->assertSame(42, ReplyAddress::conversationId('in3+c42@reply.helpdesk.test'));
    }

    public function test_anything_that_is_not_exactly_our_tag_names_no_conversation(): void
    {
        foreach ([
            'support@acme.test',          // untagged
            'support+c@acme.test',        // no id
            'support+c42x@acme.test',     // trailing junk
            'support+x42@acme.test',      // someone else's plus-addressing
            'support+c-1@acme.test',      // not a positive integer
            'c42@acme.test',              // a local part that merely looks like it
            'not an address',
            '',
        ] as $address) {
            $this->assertNull(ReplyAddress::conversationId($address), $address);
        }
    }

    public function test_an_address_on_the_reply_domain_names_its_inbox(): void
    {
        $this->assertSame(3, ReplyAddress::inboxId('in3+c42@reply.helpdesk.test'));
        $this->assertSame(3, ReplyAddress::inboxId('in3@reply.helpdesk.test'));
        $this->assertSame(3, ReplyAddress::inboxId('IN3+C42@reply.helpdesk.test'));
    }

    public function test_a_local_part_that_only_starts_like_ours_names_no_inbox(): void
    {
        $this->assertNull(ReplyAddress::inboxId('inbox@acme.test'));
        $this->assertNull(ReplyAddress::inboxId('in@acme.test'));
        $this->assertNull(ReplyAddress::inboxId('in3x@acme.test'));
        $this->assertNull(ReplyAddress::inboxId('support@acme.test'));
    }

    public function test_untagging_leaves_the_address_the_inbox_was_created_with(): void
    {
        $this->assertSame('support@acme.test', ReplyAddress::untag('support+c42@acme.test'));
        $this->assertSame('support@acme.test', ReplyAddress::untag('support@acme.test'));
        $this->assertSame('not an address', ReplyAddress::untag('not an address'));
    }
}
