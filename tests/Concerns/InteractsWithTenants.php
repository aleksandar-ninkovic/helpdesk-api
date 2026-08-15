<?php

namespace Tests\Concerns;

use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Closure;

trait InteractsWithTenants
{
    /**
     * The app's own domain, read from config rather than written out, so
     * renaming it stays a single change to TENANCY_CENTRAL_DOMAINS.
     */
    protected function centralDomain(): string
    {
        return config('tenancy.central_domains')[0];
    }

    /** A URL on the central domain, where no tenant resolves. */
    protected function centralUrl(string $path = '/'): string
    {
        return 'https://'.$this->centralDomain().$path;
    }

    /** A URL on the tenant's own subdomain, which is what ResolveTenant reads. */
    protected function urlFor(Tenant $tenant, string $path): string
    {
        return "https://{$tenant->slug}.{$this->centralDomain()}{$path}";
    }

    /**
     * Sanctum only starts a session for requests from a trusted frontend,
     * matched on the Referer — which for a tenant is its own subdomain.
     */
    protected function fromTenantFrontend(Tenant $tenant): static
    {
        return $this->withHeaders([
            'Referer' => $this->urlFor($tenant, '/'),
        ]);
    }

    /** The same, for the platform staff area on the central domain. */
    protected function fromCentralFrontend(): static
    {
        return $this->withHeaders(['Referer' => $this->centralUrl('/')]);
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
