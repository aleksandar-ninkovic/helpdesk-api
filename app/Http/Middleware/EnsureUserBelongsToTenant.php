<?php

namespace App\Http\Middleware;

use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects an identity that belongs to one tenant but is presented to
 * another.
 *
 * This is the third of three layers, and the only one that isn't
 * incidental. Session cookies are host-scoped (SESSION_DOMAIN is unset), so
 * a browser won't send one tenant's session to another in the first place;
 * and TenantScope means a foreign user wouldn't resolve even if it did.
 * This middleware states the invariant outright so it survives changes to
 * either of those — re-widening the cookie domain, or an identity that
 * arrives by some route other than the session guard, such as a token on an
 * internal service call.
 */
class EnsureUserBelongsToTenant
{
    public function __construct(protected TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && $this->context->check()
            && $user->tenant_id !== $this->context->id()) {
            abort(403, 'This account does not belong to the current tenant.');
        }

        return $next($request);
    }
}
