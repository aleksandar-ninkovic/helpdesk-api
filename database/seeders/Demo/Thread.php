<?php

namespace Database\Seeders\Demo;

use Carbon\CarbonImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * One demo conversation, written as the sequence of things that happened to it.
 *
 * This only describes; DemoConversationSeeder performs. Keeping the two apart
 * is what lets a test check the whole timeline lies in the past without
 * running any of it.
 *
 * Times are relative to when the seeder runs, so the demo always looks current
 * however long after the clone it is set up. A thread starts at an anchor
 * ("6 days ago 09:14", "90 minutes ago") and each after() moves its clock on.
 * Every step without an after() between them happens at the same moment.
 *
 * People are named by the local part of their login, "agent" for
 * agent@acme.test, so the script reads the same way the login screen does.
 * "assignee" means whoever the conversation is assigned to at that point,
 * because automatic assignment decides that and the script should not have to
 * predict it.
 */
final class Thread
{
    /** @var list<array{offset: int, action: string, args: array<string, mixed>}> */
    private array $steps = [];

    private int $cursor = 0;

    private ?string $key = null;

    private ?string $anchor = null;

    private ?string $repliesTo = null;

    private function __construct(public readonly string $inbox) {}

    /**
     * Starts a thread in the inbox whose address begins with this local part.
     */
    public static function in(string $inbox): self
    {
        return new self($inbox);
    }

    /**
     * Names the thread so another can be merged into it.
     */
    public function as(string $key): self
    {
        $this->key = $key;

        return $this;
    }

    /**
     * Makes the first email a reply to another thread's conversation, as when
     * a customer answers an old email after it was closed. Whether it lands
     * there or opens a new conversation is then up to the threader.
     */
    public function repliesTo(string $key): self
    {
        $this->repliesTo = $key;

        return $this;
    }

    /**
     * When the first step happens, as a relative date Carbon understands,
     * read in the tenant's timezone: "6 days ago 09:14", "40 minutes ago".
     */
    public function startedAt(string $anchor): self
    {
        $this->anchor = $anchor;

        return $this;
    }

    /**
     * Moves this thread's clock on, e.g. "35 minutes", "1 day 2 hours".
     */
    public function after(string $interval): self
    {
        $seconds = CarbonImmutable::createFromTimestamp(0)->add($interval)->getTimestamp();

        if ($seconds <= 0) {
            throw new InvalidArgumentException("Not a forward interval: {$interval}");
        }

        $this->cursor += $seconds;

        return $this;
    }

    /**
     * A customer's email arriving, from a file in the tenant's mail folder.
     * The first one opens the conversation; later ones are threaded onto it.
     */
    public function mail(string $file): self
    {
        return $this->step('mail', ['file' => $file]);
    }

    public function reply(string $who, string $body): self
    {
        return $this->step('reply', ['who' => $who, 'body' => $body]);
    }

    /**
     * Sends a canned response, filled in exactly as the composer would.
     */
    public function replyWith(string $who, string $shortcode): self
    {
        return $this->step('canned', ['who' => $who, 'shortcode' => $shortcode]);
    }

    public function note(string $who, string $body): self
    {
        return $this->step('note', ['who' => $who, 'body' => $body]);
    }

    public function assign(string $who): self
    {
        return $this->step('assign', ['who' => $who]);
    }

    public function status(string $status): self
    {
        return $this->step('status', ['status' => $status]);
    }

    public function priority(string $priority): self
    {
        return $this->step('priority', ['priority' => $priority]);
    }

    /**
     * Tags the conversation, as the named person.
     */
    public function tag(string $who, string ...$tags): self
    {
        return $this->step('tag', ['who' => $who, 'tags' => $tags, 'on' => 'conversation']);
    }

    /**
     * Tags the customer rather than the conversation.
     */
    public function tagContact(string $who, string ...$tags): self
    {
        return $this->step('tag', ['who' => $who, 'tags' => $tags, 'on' => 'contact']);
    }

    /**
     * Snoozes until a time relative to *now*, not to the step, e.g.
     * "tomorrow 09:00": a snooze that had already run out would have woken.
     */
    public function snooze(string $who, string $until): self
    {
        return $this->step('snooze', ['who' => $who, 'until' => $until]);
    }

    /**
     * Merges this conversation into the thread named with as().
     */
    public function mergeInto(string $who, string $key): self
    {
        return $this->step('merge', ['who' => $who, 'into' => $key]);
    }

    public function key(): ?string
    {
        return $this->key;
    }

    public function repliesToKey(): ?string
    {
        return $this->repliesTo;
    }

    /**
     * The steps with their absolute times, earliest first.
     *
     * @return list<array{at: CarbonImmutable, action: string, args: array<string, mixed>}>
     */
    public function schedule(DateTimeZone $timezone, CarbonImmutable $now): array
    {
        if ($this->anchor === null) {
            throw new InvalidArgumentException("A thread in {$this->inbox} has no startedAt().");
        }

        if (($this->steps[0]['action'] ?? null) !== 'mail') {
            throw new InvalidArgumentException("A thread in {$this->inbox} must open with an email.");
        }

        // modify() on the given instant rather than parse(), which would read
        // the phrase against the machine's clock and make "now" untestable.
        // In the tenant's timezone, so "09:14" is nine in the morning there.
        $start = $now->setTimezone($timezone)->modify($this->anchor)->setTimezone('UTC');

        return array_map(fn (array $step) => [
            'at' => $start->addSeconds($step['offset']),
            'action' => $step['action'],
            'args' => $step['args'],
        ], $this->steps);
    }

    private function step(string $action, array $args): self
    {
        $this->steps[] = ['offset' => $this->cursor, 'action' => $action, 'args' => $args];

        return $this;
    }
}
