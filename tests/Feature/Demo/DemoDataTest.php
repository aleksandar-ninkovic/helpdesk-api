<?php

namespace Tests\Feature\Demo;

use App\Enums\ConversationStatus;
use App\Models\Conversation;
use App\Models\InboundEmail;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\Demo\MailClient;
use Database\Seeders\DemoConversationSeeder;
use Database\Seeders\TenantSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The demo data is what someone trying the app sees first, and it is played
 * through the application rather than written directly, so a change anywhere
 * on that path can break it. Nothing else would notice until the next person
 * ran the setup script.
 */
class DemoDataTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('s3');
    }

    public function test_the_whole_demo_plays_through_the_application(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(
            0,
            InboundEmail::query()->where('status', '!=', InboundEmail::STATUS_PROCESSED)->count(),
            'Every demo email should have been ingested.',
        );

        // Follow-ups were threaded rather than opening conversations of their
        // own: there is exactly one conversation per thread in the scripts.
        $this->assertSame($this->threadCount(), Conversation::acrossAllTenants()->count());

        $this->assertTrue(
            Conversation::acrossAllTenants()->where('status', ConversationStatus::Snoozed)->exists(),
        );

        // The clock was moved: nothing was recorded "now".
        $this->assertTrue(
            Message::acrossAllTenants()->where('created_at', '>=', now()->subMinute())->doesntExist(),
        );
    }

    public function test_seeding_twice_does_not_duplicate_anything(): void
    {
        $this->seed(DatabaseSeeder::class);
        $before = Message::acrossAllTenants()->count();

        $this->seed(DatabaseSeeder::class);

        $this->assertSame($before, Message::acrossAllTenants()->count());
    }

    /**
     * Setup runs whenever someone happens to run it, and a step dated in the
     * future would fail it at some times of day and not others. So every
     * hour of a day is tried, which covers early morning in every tenant's
     * timezone.
     */
    public function test_every_step_lies_in_the_past_whatever_the_time_of_day(): void
    {
        $this->seed(TenantSeeder::class);

        $day = CarbonImmutable::parse('2026-12-14 00:05', 'UTC');

        for ($hour = 0; $hour < 24; $hour++) {
            $now = $day->addHours($hour);

            foreach ((new DemoConversationSeeder)->timeline($now) as $step) {
                $this->assertTrue(
                    $step['at']->lessThanOrEqualTo($now),
                    "A {$step['action']} step is in the future when the demo is set up at {$now}.",
                );
            }
        }
    }

    public function test_every_demo_email_exists_and_has_a_unique_message_id(): void
    {
        $files = glob(database_path('demo/incoming/*.eml'));

        foreach (glob(database_path('demo/*/conversations.php')) as $script) {
            preg_match_all("/->mail\\('([^']+)'\\)/", file_get_contents($script), $matches);

            foreach ($matches[1] as $file) {
                $this->assertFileExists(dirname($script).'/mail/'.$file);
                $files[] = dirname($script).'/mail/'.$file;
            }
        }

        $ids = array_map(fn ($file) => MailClient::messageId(file_get_contents($file)), $files);

        $this->assertNotContains(null, $ids, 'Every demo email needs a Message-ID.');

        // A repeated Message-ID is taken for a redelivery and dropped, which
        // would quietly lose a customer's email from the demo.
        $this->assertSame(array_unique($ids), $ids, 'Two demo emails share a Message-ID.');

        // A held-back reply names a message the seed creates; one that names
        // nothing would fail only when a reviewer reached it.
        foreach (glob(database_path('demo/incoming/*.eml')) as $file) {
            $answers = MailClient::header(file_get_contents($file), 'X-Demo-Replies-To');

            if ($answers !== null) {
                $this->assertContains(trim($answers, '<> '), $ids, basename($file).' answers an email the demo does not contain.');
            }
        }
    }

    public function test_held_back_emails_arrive_one_at_a_time_and_thread_onto_the_demo(): void
    {
        $this->seed(DatabaseSeeder::class);

        $vat = $this->conversationOf('20261203.0418.ih@kestrel-design.hr');
        $boots = $this->conversationOf('a83d2e44-1b9f-4f0c-8d5e-6c1e0b7f9a22@example.com');
        $this->assertSame(ConversationStatus::Pending, $vat->status);
        $this->assertSame(ConversationStatus::Snoozed, $boots->status);

        $before = Conversation::acrossAllTenants()->count();
        $held = count(glob(database_path('demo/incoming/*.eml')));
        $replies = collect(glob(database_path('demo/incoming/*.eml')))
            ->filter(fn ($file) => MailClient::header(file_get_contents($file), 'X-Demo-Replies-To') !== null)
            ->count();

        $this->artisan('demo:deliver')->expectsOutputToContain('Two-factor codes')->assertSuccessful();
        $this->assertSame($before + 1, Conversation::acrossAllTenants()->count());

        for ($i = 1; $i < $held; $i++) {
            $this->artisan('demo:deliver')->assertSuccessful();
        }

        $this->artisan('demo:deliver')->expectsOutputToContain('have been delivered')->assertSuccessful();

        $this->assertSame(0, InboundEmail::query()->where('status', '!=', InboundEmail::STATUS_PROCESSED)->count());

        // Replies thread onto the conversation they answer and bring it back,
        // a pending one by reopening and a snoozed one by waking, except the
        // answer to a closed conversation, which starts a new one.
        $this->assertSame(ConversationStatus::Open, $vat->fresh()->status);
        $this->assertSame(ConversationStatus::Open, $boots->fresh()->status);
        $this->assertSame($before + ($held - $replies) + 1, Conversation::acrossAllTenants()->count());
    }

    private function conversationOf(string $messageId): Conversation
    {
        return Message::acrossAllTenants()->where('source_message_id', $messageId)->firstOrFail()->conversation;
    }

    private function threadCount(): int
    {
        return collect(glob(database_path('demo/*/conversations.php')))
            ->sum(fn ($script) => count(require $script));
    }
}
