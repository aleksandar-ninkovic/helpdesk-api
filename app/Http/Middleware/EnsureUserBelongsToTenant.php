<?php

namespace App\Http\Middleware;

use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects a session that was established on one tenant but presented to
 * another.
 *
 * This matters because SESSION_DOMAIN is ".laravel12.test", so the browser
 * sends the same session cookie to every tenant subdomain. In practice
 * TenantScope already blocks this — the session guard's user lookup is
 * tenant-scoped, so a foreign user simply doesn't resolve and the request
 * is unauthenticated. This middleware is the explicit second line: it keeps
 * the invariant stated and tested rather than emergent, so that removing or
 * bypassing the global scope can't quietly turn into a cross-tenant hole.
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
