<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the current tenant from the request's subdomain and hands it to
 * TenantContext, which everything else reads from.
 */
class ResolveTenant
{
    /** @param  TenantContext  $context  the singleton this fills in for the request */
    public function __construct(protected TenantContext $context) {}

    /**
     * Turns the request's host into the current tenant.
     *
     * A subdomain that matches no tenant is a 404 rather than an unscoped
     * request: unscoped is the dangerous state, so it must never be reached by
     * typing an address.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $host = $request->getHost();

        if (in_array($host, config('tenancy.central_domains'), true)) {
            return $next($request);
        }

        $slug = $this->slugFromHost($host);

        // An unknown subdomain is a 404, not a redirect to the central
        // domain: leaking "this tenant doesn't exist" vs "you can't see it"
        // is the same answer here, and 404 avoids an open redirect surface.
        $tenant = $slug === null
            ? abort(404)
            : Tenant::where('slug', $slug)->firstOrFail();

        $this->context->set($tenant);

        return $next($request);
    }

    /**
     * Pull "acme" out of "acme.helpdesk.test" for any configured central
     * domain. Returns null for hosts that aren't under one.
     */
    protected function slugFromHost(string $host): ?string
    {
        foreach (config('tenancy.central_domains') as $central) {
            $suffix = '.'.$central;

            if (str_ends_with($host, $suffix)) {
                $slug = substr($host, 0, -strlen($suffix));

                // Only single-label subdomains are tenants; the wildcard TLS
                // cert doesn't cover deeper nesting either (a.b.domain).
                return $slug !== '' && ! str_contains($slug, '.') ? $slug : null;
            }
        }

        return null;
    }
}
