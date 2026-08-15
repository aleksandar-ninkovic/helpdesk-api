<?php

namespace App\Tenancy;

use App\Models\Tenant;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Queue;

/**
 * Carries the tenant across the queue boundary.
 *
 * A queued job runs in a worker with no request behind it, so nothing resolves
 * a tenant — and TenantScope treats "no tenant" as "don't filter", which is
 * right for console tooling and wrong for a job that came from a tenant's
 * request. Left alone, a job written the obvious way would read and write
 * across every tenant, silently, off the request cycle. That is the same shape
 * as the central-domain hole, minus the HTTP.
 *
 * So this is opt-out rather than opt-in: the tenant is stamped into every
 * payload at dispatch and restored before the job runs, without the job or its
 * author having to know. Jobs dispatched outside any tenant (console commands,
 * platform-level work) carry null and run unscoped, as they should.
 */
class QueueTenancy
{
    /**
     * Whatever was current before each job took over, keyed by job uuid.
     *
     * @var array<string, Tenant|null>
     */
    private static array $displaced = [];

    public static function register(TenantContext $context): void
    {
        Queue::createPayloadUsing(
            fn () => ['tenant_id' => $context->id()]
        );

        Queue::before(function (JobProcessing $event) use ($context) {
            static::$displaced[static::key($event->job)] = $context->current();

            $tenantId = $event->job->payload()['tenant_id'] ?? null;

            $context->set($tenantId === null ? null : Tenant::find($tenantId));
        });

        /*
         * Restores rather than clears, which matters more than it looks.
         *
         * Under the sync driver a job runs inline, inside the request that
         * dispatched it — so clearing here would destroy the *request's* tenant,
         * not just the job's. That surfaced immediately: with two listeners on
         * one event, the first job finished and wiped the context, and the
         * second was then dispatched with a payload carrying no tenant at all.
         *
         * Keyed by job uuid because a failing job raises both
         * JobExceptionOccurred and JobFailed, and an unkeyed stack would be
         * popped twice for one job.
         */
        $restore = function (JobProcessed|JobFailed|JobExceptionOccurred $event) use ($context) {
            $key = static::key($event->job);

            if (array_key_exists($key, static::$displaced)) {
                $context->set(static::$displaced[$key]);
                unset(static::$displaced[$key]);
            }
        };

        Queue::after($restore);
        Queue::failing($restore);
        Queue::exceptionOccurred($restore);
    }

    private static function key(Job $job): string
    {
        return $job->uuid() ?? $job->getJobId() ?? spl_object_hash($job);
    }
}
