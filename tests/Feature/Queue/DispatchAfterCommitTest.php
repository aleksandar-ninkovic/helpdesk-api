<?php

namespace Tests\Feature\Queue;

use App\Models\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A queue is not part of a database transaction.
 *
 * Without after_commit, a job is published the moment it's dispatched — even
 * from inside an open transaction — so a worker can pick it up and query for
 * rows that haven't been committed, or that never will be. That was live:
 * rolling back a transaction left two jobs queued for a message row that did
 * not exist.
 *
 * These run against the database driver with the flag toggled explicitly,
 * rather than the rabbitmq connection the application uses, because the point
 * is the behaviour rather than the broker. The real connection carries the
 * same setting.
 */
class DispatchAfterCommitTest extends TestCase
{
    use RefreshDatabase;

    private function queuedJobs(): int
    {
        return DB::table('jobs')->count();
    }

    public function test_without_the_flag_a_rolled_back_transaction_still_queues_work(): void
    {
        config([
            'queue.default' => 'database',
            'queue.connections.database.after_commit' => false,
        ]);

        // Pins the behaviour being defended against, so the fix below is
        // demonstrably a fix rather than a no-op.
        DB::transaction(function () {
            Tenant::factory()->create();
            HarmlessJob::dispatch();

            $this->assertSame(1, $this->queuedJobs(), 'published before the commit');
        });
    }

    public function test_with_the_flag_a_rolled_back_transaction_queues_nothing(): void
    {
        config([
            'queue.default' => 'database',
            'queue.connections.database.after_commit' => true,
        ]);

        try {
            DB::transaction(function () {
                Tenant::factory()->create();
                HarmlessJob::dispatch();

                throw new \RuntimeException('something went wrong after dispatching');
            });
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertSame(0, $this->queuedJobs(), 'a job must not outlive the write it describes');
    }

    public function test_with_the_flag_a_committed_transaction_still_queues_the_work(): void
    {
        config([
            'queue.default' => 'database',
            'queue.connections.database.after_commit' => true,
        ]);

        DB::transaction(function () {
            Tenant::factory()->create();
            HarmlessJob::dispatch();

            $this->assertSame(0, $this->queuedJobs(), 'held until the commit');
        });

        $this->assertSame(1, $this->queuedJobs(), 'released once committed');
    }
}

class HarmlessJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        //
    }
}
