<?php

namespace Database\Seeders;

use App\Actions\MergeConversations;
use App\Actions\RecordMessage;
use App\Actions\SnoozeConversation;
use App\Enums\ConversationPriority;
use App\Enums\ConversationStatus;
use App\Enums\MessageVisibility;
use App\Mail\Ingestion\ReplyAddress;
use App\Messages\CannedResponseRenderer;
use App\Models\CannedResponse;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\InboundEmail;
use App\Models\Message;
use App\Models\Notification;
use App\Models\Tag;
use App\Models\Tenant;
use App\Models\User;
use App\Search\Contracts\MessageIndexer;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Seeders\Demo\Thread;
use DateTimeZone;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * Plays the demo conversations in database/demo/<tenant>/conversations.php
 * through the application, as if they had happened over the past few weeks.
 *
 * Nothing here writes a conversation or message row itself. Customer email goes
 * through mail:ingest, the same path a provider's webhook takes, and agents act
 * through the same actions the controllers call. That way routing, threading,
 * automatic assignment, notifications, the activity feed, outbound mail and the
 * search index are all filled in by the code being shown, and a demo that looks
 * right is evidence that the code is.
 *
 * Two things make that work:
 *
 *  - The clock. Every step runs with Carbon's "now" set to the moment it
 *    happened, so timestamps written anywhere along the way are realistic
 *    rather than all reading "just now".
 *  - The queue runs synchronously for the duration, so each step's
 *    consequences have finished before the next step starts, in the order a
 *    worker would have run them, and the seeder only returns once everything
 *    is done. Nothing is left for a worker to pick up afterwards.
 */
class DemoConversationSeeder extends Seeder
{
    /** @var array<int, int> conversation id per thread, by spl_object_id */
    private array $conversations = [];

    /** @var array<string, Thread> threads that can be merged into, by key */
    private array $named = [];

    private CarbonImmutable $realNow;

    public function run(TenantContext $context, MessageIndexer $indexer): void
    {
        if (Conversation::acrossAllTenants()->exists()) {
            $this->command?->warn('Conversations already exist; skipping the demo conversations.');

            return;
        }

        $now = $this->realNow = CarbonImmutable::now();
        $steps = $this->timeline($now);

        // With no conversations in the database, anything already in the
        // index is left over from an earlier one, and its ids would collide
        // with the rows about to be created. Starting it afresh is safe for
        // the same reason the guard above is.
        $indexer->deleteIndex();
        $indexer->ensureIndex();

        $queue = config('queue.default');
        config(['queue.default' => 'sync']);

        try {
            foreach ($steps as $step) {
                Carbon::setTestNow($step['at']);

                $this->perform($context, $step);
            }
        } finally {
            Carbon::setTestNow();
            Auth::forgetUser();
            config(['queue.default' => $queue]);
        }

        $this->markOldNotificationsRead($now);

        $indexer->refresh();

        $this->command?->info(sprintf('Played %d steps across %d conversations.', count($steps), count($this->conversations)));
    }

    /**
     * Every step of every tenant's script, earliest first.
     *
     * Public so a test can check the whole timeline lies in the past without
     * performing any of it: a step dated in the future would make setup fail
     * at some times of day and not others.
     *
     * @return list<array{at: CarbonImmutable, tenant: Tenant, thread: Thread, action: string, args: array<string, mixed>}>
     */
    public function timeline(CarbonImmutable $now): array
    {
        $steps = [];
        $order = 0;

        foreach (glob(database_path('demo/*/conversations.php')) as $script) {
            $slug = basename(dirname($script));
            $tenant = Tenant::where('slug', $slug)->firstOrFail();

            /** @var list<Thread> $threads */
            $threads = require $script;

            foreach ($threads as $thread) {
                if ($thread->key() !== null) {
                    $this->named[$slug.'/'.$thread->key()] = $thread;
                }

                foreach ($thread->schedule(new DateTimeZone($tenant->timezone), $now) as $step) {
                    if ($step['at']->greaterThan($now)) {
                        throw new RuntimeException(sprintf(
                            'A %s step in %s/%s is dated in the future (%s).',
                            $step['action'], $slug, $thread->inbox, $step['at']->toIso8601String(),
                        ));
                    }

                    $steps[] = $step + ['tenant' => $tenant, 'thread' => $thread, 'order' => $order++];
                }
            }
        }

        // By time, and by script order between steps at the same moment, so
        // that "reply, then resolve" in one breath keeps its order.
        usort($steps, fn ($a, $b) => [$a['at'], $a['order']] <=> [$b['at'], $b['order']]);

        return $steps;
    }

    private function perform(TenantContext $context, array $step): void
    {
        $tenant = $step['tenant'];
        $thread = $step['thread'];
        $args = $step['args'];

        if ($step['action'] === 'mail') {
            // Outside any tenant, as a webhook would be: working out which
            // tenant the mail belongs to is the router's job, not ours.
            $this->ingest($context, $tenant, $thread, $args['file']);

            return;
        }

        $context->runFor($tenant, function () use ($thread, $step, $args) {
            $conversation = Conversation::findOrFail($this->conversations[spl_object_id($thread)]);

            $actor = isset($args['who']) ? $this->person($args['who'], $conversation) : null;

            // The audit log reads its actor from the authenticated user, as it
            // would during the request that performed the action.
            $actor !== null ? Auth::setUser($actor) : Auth::forgetUser();

            match ($step['action']) {
                'canned' => app(RecordMessage::class)(
                    conversation: $conversation,
                    author: $actor,
                    body: app(CannedResponseRenderer::class)->render(
                        CannedResponse::query()
                            ->where('shortcode', $args['shortcode'])
                            ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', $actor->id))
                            ->firstOrFail(),
                        $conversation,
                        $actor,
                    ),
                ),
                'reply', 'note' => app(RecordMessage::class)(
                    conversation: $conversation,
                    author: $actor,
                    body: trim($args['body']),
                    visibility: $step['action'] === 'note' ? MessageVisibility::Internal : MessageVisibility::Public,
                ),
                'assign' => $conversation->update(['assignee_id' => $actor->id]),
                'status' => $conversation->update(['status' => ConversationStatus::from($args['status'])]),
                'priority' => $conversation->update(['priority' => ConversationPriority::from($args['priority'])]),
                'tag' => $this->tag($args['on'] === 'contact' ? $conversation->contact : $conversation, $args['tags'], $actor),
                'snooze' => app(SnoozeConversation::class)(
                    $conversation,
                    // Against the real clock: a snooze that had already run out
                    // would have woken, and the point is to show one waiting.
                    $this->realNow->setTimezone($step['tenant']->timezone)->modify($args['until']),
                    $actor,
                ),
                'merge' => app(MergeConversations::class)(
                    $conversation,
                    Conversation::findOrFail($this->conversationFor($step['tenant'], $args['into']))->resolveMerged(),
                ),
            };
        });
    }

    /**
     * Feeds one of the tenant's .eml files through mail:ingest.
     *
     * The file is a customer's message as they wrote it. What a mail client
     * would add on sending is added here instead, because it depends on when
     * the step runs and on what the conversation already holds:
     *
     *  - Date, set to the step's moment.
     *  - On a follow-up, In-Reply-To and References naming the messages
     *    already in the thread, and, when it answers an agent, the tagged
     *    reply address that agent's email carried. Both are what threading
     *    keys on, and an agent's Message-ID only exists once it was sent.
     */
    private function ingest(TenantContext $context, Tenant $tenant, Thread $thread, string $file): void
    {
        $raw = file_get_contents(database_path("demo/{$tenant->slug}/mail/{$file}"))
            ?: throw new RuntimeException("Missing demo mail: {$tenant->slug}/mail/{$file}");

        $messageId = preg_match('/^Message-ID:\s*<([^>]+)>/mi', $raw, $m) === 1
            ? $m[1]
            : throw new RuntimeException("{$file} has no Message-ID, which the demo uses to find what it created.");

        $headers = ['Date' => CarbonImmutable::now()->toRfc2822String()];
        $replacements = [];

        // A follow-up answers its own thread; a thread that repliesTo()
        // another opens by answering that one.
        $parentId = $this->conversations[spl_object_id($thread)]
            ?? ($thread->repliesToKey() !== null ? $this->conversationFor($tenant, $thread->repliesToKey()) : null);

        if ($parentId !== null) {
            $context->runFor($tenant, function () use ($parentId, &$headers, &$replacements) {
                $conversation = Conversation::findOrFail($parentId);

                $chain = $conversation->messages()->whereNotNull('source_message_id')->oldest('id')->get();
                $last = $chain->last() ?? throw new RuntimeException('A follow-up needs something to follow.');

                $headers['In-Reply-To'] = "<{$last->source_message_id}>";
                $headers['References'] = $chain->map(fn ($m) => "<{$m->source_message_id}>")->implode(' ');

                if ($last->author instanceof User) {
                    $headers['To'] = ReplyAddress::for($conversation->inbox, $conversation);
                }

                // As the customer's mail client would print it, in local
                // time; the tenant's timezone stands in for the customer's.
                $replacements['{{replied_to_date}}'] = $last->created_at
                    ->setTimezone($conversation->tenant->timezone)
                    ->format('D, j M Y \a\t H:i');
            });
        }

        $raw = strtr($this->withHeaders($raw, $headers), $replacements);

        $path = tempnam(sys_get_temp_dir(), 'demo-mail-');
        file_put_contents($path, $raw);

        try {
            Artisan::call('mail:ingest', ['file' => $path]);
        } finally {
            unlink($path);
        }

        $inbound = InboundEmail::query()->where('message_id', $messageId)->latest('id')->firstOrFail();

        if ($inbound->status !== InboundEmail::STATUS_PROCESSED) {
            throw new RuntimeException("{$file} was not ingested: {$inbound->status} ".($inbound->error ?? ''));
        }

        $message = Message::acrossAllTenants()->where('source_message_id', $messageId)->firstOrFail();

        $this->conversations[spl_object_id($thread)] ??= $message->conversation_id;
    }

    /**
     * Replaces or adds headers at the top of the header block.
     */
    private function withHeaders(string $raw, array $headers): string
    {
        [$head, $body] = preg_split('/\r?\n\r?\n/', $raw, 2) + [1 => ''];

        foreach (array_keys($headers) as $name) {
            $head = preg_replace('/^'.preg_quote($name, '/').':.*(\r?\n[ \t].*)*\r?\n?/mi', '', $head);
        }

        $added = collect($headers)->map(fn ($value, $name) => "{$name}: {$value}")->implode("\n");

        return $added."\n".rtrim($head)."\n\n".$body;
    }

    /**
     * Resolves a name from the script to a person in the current tenant.
     */
    private function person(string $who, Conversation $conversation): User
    {
        if ($who === 'assignee') {
            return $conversation->assignee
                ?? throw new RuntimeException("Conversation {$conversation->id} has no assignee to act as.");
        }

        $slug = $conversation->tenant->slug;

        return User::where('email', "{$who}@{$slug}.test")->firstOrFail();
    }

    /**
     * Tags the way TaggingController does: normalised, reusing what exists.
     */
    private function tag(Conversation|Contact $subject, array $names, User $by): void
    {
        foreach ($names as $name) {
            $tag = Tag::firstOrCreate(['name' => Tag::normalise($name)]);

            $subject->tags()->syncWithoutDetaching([$tag->getKey() => ['applied_by_id' => $by->getKey()]]);
        }
    }

    private function conversationFor(Tenant $tenant, string $key): int
    {
        $thread = $this->named["{$tenant->slug}/{$key}"]
            ?? throw new RuntimeException("No thread named {$key} in {$tenant->slug}.");

        return $this->conversations[spl_object_id($thread)]
            ?? throw new RuntimeException("Thread {$key} is merged into before it has started.");
    }

    /**
     * Anything older than a day has been seen, as it would have been by a team
     * that works its queue, so the bell shows today's count rather than the
     * whole history. Unscoped on purpose: this is the seeder tidying every
     * tenant at once, outside any request.
     */
    private function markOldNotificationsRead(CarbonImmutable $now): void
    {
        Notification::acrossAllTenants()
            ->whereNull('read_at')
            ->where('created_at', '<', $now->subDay())
            ->update(['read_at' => $now->subDay()]);
    }
}
