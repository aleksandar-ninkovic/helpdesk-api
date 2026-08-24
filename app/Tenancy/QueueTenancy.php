<?php

namespace App\Tenancy;

use App\Models\Tenant;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Queue;
use WeakMap;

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
     * Whatever was current before each job took over, keyed by the job itself.
     *
     * A WeakMap rather than an array so this cannot grow without bound. Keying
     * by uuid would rely on one of the completion events always firing to
     * remove the entry — probably true, since every path that skips them also
     * ends the process, but that's an argument about framework internals
     * rather than a guarantee, and unbounded growth is a bad thing to be wrong
     * about. A weak reference is reclaimed when the job is collected whether
     * or not anything fired, so the size is bounded by jobs actually in
     * flight.
     *
     * @var WeakMap<object, Tenant|null>
     */
    private static ?WeakMap $displaced = null;

    /**
     * Wires tenant propagation into the queue, once, from a service provider.
     *
     * Three hooks: the current tenant is written into every payload at
     * dispatch, restored before a job runs, and the displaced context put back
     * afterwards. Opt-out rather than opt-in, because a job written the
     * obvious way would otherwise run unscoped and read across every tenant
     * without anything looking wrong.
     */
    public static function register(TenantContext $context): void
    {
        static::$displaced = new WeakMap;

        Queue::createPayloadUsing(
            fn () => ['tenant_id' => $context->id()]
        );

        Queue::before(function (JobProcessing $event) use ($context) {
            static::$displaced[$event->job] = $context->current();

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
         * Keyed per job because a failing job raises both JobExceptionOccurred
         * and JobFailed, and an unkeyed stack would be unwound twice for one
         * job. The entry is removed on the first of them to arrive, so the
         * second is a no-op.
         */
        $restore = function (JobProcessed|JobFailed|JobExceptionOccurred $event) use ($context) {
            if (! isset(static::$displaced[$event->job])) {
                return;
            }

            $context->set(static::$displaced[$event->job]);
            unset(static::$displaced[$event->job]);
        };

        Queue::after($restore);
        Queue::failing($restore);
        Queue::exceptionOccurred($restore);
    }

    /** Jobs still in flight, for the test that pins the bound. */
    public static function displacedCount(): int
    {
        return static::$displaced === null ? 0 : count(static::$displaced);
    }
}
