<?php

namespace App\Tenancy;

use App\Models\Tenant;
use Closure;
use RuntimeException;

/**
 * The single source of truth for "which tenant is this request/job for?".
 *
 * Everything else — global scopes, middleware, queued jobs — asks this
 * class rather than reaching into the request or the authenticated user.
 * That keeps the answer swappable: if identity ever stops coming from a
 * session cookie (e.g. a signed token on an internal service-to-service
 * call), only the resolvers change, not every call site.
 *
 * Registered as a singleton, so it lives for one request or one job.
 */
class TenantContext
{
    protected ?Tenant $tenant = null;

    /**
     * Makes this the current tenant for the rest of the request or job.
     *
     * @param  ?Tenant  $tenant  null clears it, which un-scopes every query —
     *                           see the class docblock before doing that
     */
    public function set(?Tenant $tenant): void
    {
        $this->tenant = $tenant;
    }

    /**
     * The resolved tenant, if there is one.
     *
     * @return ?Tenant null on the central domain and in unscoped console work,
     *                 both of which are legitimate states rather than errors
     */
    public function current(): ?Tenant
    {
        return $this->tenant;
    }

    /**
     * @throws RuntimeException when no tenant is set.
     */
    public function currentOrFail(): Tenant
    {
        return $this->tenant ?? throw new RuntimeException('No tenant is currently resolved.');
    }

    /**
     * The current tenant's primary key, for stamping rows and payloads without
     * loading the model.
     */
    public function id(): ?int
    {
        return $this->tenant?->getKey();
    }

    /**
     * Whether a tenant is resolved at all.
     *
     * TenantScope asks this before filtering, which is why "no context" means
     * unscoped rather than empty.
     */
    public function check(): bool
    {
        return $this->tenant !== null;
    }

    /** Drops the current tenant, returning to the unscoped state. */
    public function forget(): void
    {
        $this->tenant = null;
    }

    /**
     * Run a callback with the given tenant as the current one, restoring
     * whatever was set before (even if the callback throws).
     *
     * This is the seam for contexts that have no HTTP request to resolve
     * from — queued jobs, artisan commands, tests.
     *
     * Careful when dispatching from inside the callback: Job::dispatch()
     * returns a PendingDispatch that only dispatches when it is destroyed, so
     *
     *     runFor($tenant, fn () => SomeJob::dispatch())   // wrong
     *
     * returns that object, keeps it alive past the restore below, and pushes
     * the job with the tenant already gone. Use a block closure so it is
     * destroyed inside:
     *
     *     runFor($tenant, function () { SomeJob::dispatch(); })
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function runFor(?Tenant $tenant, Closure $callback): mixed
    {
        $previous = $this->tenant;
        $this->tenant = $tenant;

        try {
            return $callback();
        } finally {
            $this->tenant = $previous;
        }
    }
}
