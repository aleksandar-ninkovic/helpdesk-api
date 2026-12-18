<?php

namespace Tests\Feature\Demo;

use App\Enums\ConversationStatus;
use App\Models\Conversation;
use App\Models\InboundEmail;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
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
        $ids = [];

        foreach (glob(database_path('demo/*/conversations.php')) as $script) {
            $folder = dirname($script).'/mail/';
            $source = file_get_contents($script);

            preg_match_all("/->mail\('([^']+)'\)/", $source, $matches);

            foreach ($matches[1] as $file) {
                $this->assertFileExists($folder.$file);

                $this->assertMatchesRegularExpression('/^Message-ID:\s*<([^>]+)>/mi', file_get_contents($folder.$file));
                preg_match('/^Message-ID:\s*<([^>]+)>/mi', file_get_contents($folder.$file), $id);

                // A repeated Message-ID is taken for a redelivery and dropped,
                // which would quietly lose a customer's email from the demo.
                $this->assertNotContains($id[1], $ids, "{$file} reuses a Message-ID.");
                $ids[] = $id[1];
            }
        }

        $this->assertNotEmpty($ids);
    }

    private function threadCount(): int
    {
        return collect(glob(database_path('demo/*/conversations.php')))
            ->sum(fn ($script) => count(require $script));
    }
}
