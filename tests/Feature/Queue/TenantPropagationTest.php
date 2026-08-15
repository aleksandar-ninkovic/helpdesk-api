<?php

namespace Tests\Feature\Queue;

use App\Models\Tenant;
use App\Tenancy\QueueTenancy;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * The point of the whole queue step: a job must run inside the tenant it was
 * dispatched from, without knowing anything about tenancy itself.
 *
 * These deliberately avoid the sync driver. Sync runs a job inline, in the
 * request that dispatched it, where the context is already set — so it would
 * pass whether or not any of this worked.
 */
class TenantPropagationTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // A real queue, so dispatch and execution are genuinely separated.
        config(['queue.default' => 'database']);
        RecordsItsTenant::$seen = [];
    }

    public function test_a_dispatched_payload_carries_the_current_tenant(): void
    {
        $tenant = Tenant::factory()->create();

        $this->asTenant($tenant, function () {
            // Not an arrow fn: PendingDispatch dispatches from its destructor,
            // and returning it would keep it alive until after runFor() had
            // restored the context — dispatching outside the tenant entirely.
            RecordsItsTenant::dispatch();
        });

        $payload = json_decode(DB::table('jobs')->sole()->payload, true);

        $this->assertSame($tenant->id, $payload['tenant_id']);
    }

    public function test_a_job_runs_inside_the_tenant_it_was_dispatched_from(): void
    {
        $tenant = Tenant::factory()->create();

        $this->asTenant($tenant, function () {
            RecordsItsTenant::dispatch();
        });

        // Nothing is resolving a tenant now — exactly the worker's position.
        $this->assertFalse(app(TenantContext::class)->check());

        $this->artisan('queue:work', ['--once' => true])->assertExitCode(0);

        $this->assertSame([$tenant->id], RecordsItsTenant::$seen);
    }

    public function test_two_jobs_from_different_tenants_do_not_bleed(): void
    {
        $acme = Tenant::factory()->create();
        $globex = Tenant::factory()->create();

        $this->asTenant($acme, function () {
            RecordsItsTenant::dispatch();
        });
        $this->asTenant($globex, function () {
            RecordsItsTenant::dispatch();
        });

        $this->artisan('queue:work', ['--once' => true]);
        $this->artisan('queue:work', ['--once' => true]);

        $this->assertSame([$acme->id, $globex->id], RecordsItsTenant::$seen);
    }

    public function test_a_job_dispatched_with_no_tenant_runs_with_none(): void
    {
        RecordsItsTenant::dispatch();

        $this->artisan('queue:work', ['--once' => true]);

        $this->assertSame([null], RecordsItsTenant::$seen);
    }

    public function test_the_context_is_restored_rather_than_cleared_after_a_job(): void
    {
        $outer = Tenant::factory()->create();
        $inner = Tenant::factory()->create();
        $context = app(TenantContext::class);

        // Sync puts the job inline, inside a request that already has a
        // tenant. Clearing instead of restoring would strand the caller with
        // no tenant — which is precisely what broke the first time.
        config(['queue.default' => 'sync']);

        $context->set($outer);
        $this->asTenant($inner, function () {
            RecordsItsTenant::dispatch();
        });

        $this->assertSame($inner->id, RecordsItsTenant::$seen[0]);
        $this->assertSame(
            $outer->id,
            $context->id(),
            'the dispatching context must survive an inline job'
        );
    }

    public function test_in_flight_bookkeeping_does_not_accumulate(): void
    {
        $tenant = Tenant::factory()->create();

        foreach (range(1, 5) as $ignored) {
            $this->asTenant($tenant, function () {
                RecordsItsTenant::dispatch();
            });
            $this->artisan('queue:work', ['--once' => true]);
        }

        $this->assertSame(0, QueueTenancy::displacedCount());
    }

    public function test_bookkeeping_is_reclaimed_even_when_no_completion_event_fires(): void
    {
        $tenant = Tenant::factory()->create();
        $context = app(TenantContext::class);

        // Simulate the case the WeakMap exists for: a job that starts and then
        // vanishes without any of after/failing/exceptionOccurred arriving.
        // Keyed by uuid this would leak an entry forever; keyed weakly by the
        // job, dropping the last reference is enough.
        $job = new class
        {
            public function uuid(): string
            {
                return 'orphan';
            }

            /** @return array<string, mixed> */
            public function payload(): array
            {
                return [];
            }
        };

        event(new JobProcessing('database', $job));
        $this->assertSame(1, QueueTenancy::displacedCount(), 'the entry should exist while the job does');

        unset($job);

        $this->assertSame(
            0,
            QueueTenancy::displacedCount(),
            'a job that disappears without completing must not leave bookkeeping behind'
        );

        $context->forget();
    }
}

/**
 * Knows nothing about tenancy — which is the assertion. If this had to opt in,
 * every future job would be one forgotten trait away from reading every tenant.
 */
class RecordsItsTenant implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** @var array<int, int|null> */
    public static array $seen = [];

    public function handle(TenantContext $context): void
    {
        static::$seen[] = $context->id();
    }
}
