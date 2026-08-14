<?php

namespace Tests\Concerns;

use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Closure;

trait InteractsWithTenants
{
    /** A URL on the tenant's own subdomain, which is what ResolveTenant reads. */
    protected function urlFor(Tenant $tenant, string $path): string
    {
        return "https://{$tenant->slug}.laravel12.test{$path}";
    }

    /**
     * Sanctum only starts a session for requests from a trusted frontend,
     * matched on the Referer — which for a tenant is its own subdomain.
     */
    protected function fromTenantFrontend(Tenant $tenant): static
    {
        return $this->withHeaders([
            'Referer' => "https://{$tenant->slug}.laravel12.test/",
        ]);
    }

    /**
     * Build fixtures inside a tenant's context, so BelongsToTenant stamps
     * them consistently. Tests have no request to resolve a tenant from,
     * which is the same position a queued job is in.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    protected function asTenant(Tenant $tenant, Closure $callback): mixed
    {
        return app(TenantContext::class)->runFor($tenant, $callback);
    }
}
