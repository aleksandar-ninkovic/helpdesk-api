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

    public function set(?Tenant $tenant): void
    {
        $this->tenant = $tenant;
    }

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

    public function id(): ?int
    {
        return $this->tenant?->getKey();
    }

    public function check(): bool
    {
        return $this->tenant !== null;
    }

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
