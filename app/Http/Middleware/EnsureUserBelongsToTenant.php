<?php

namespace App\Http\Middleware;

use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps an identity and the tenant it's presented to in agreement, in both
 * directions.
 *
 * The mismatch case is defence in depth: session cookies are host-scoped and
 * TenantScope already stops a foreign tenant's user resolving, so it should
 * be unreachable.
 *
 * The no-tenant case is not. The central domain deliberately resolves no
 * tenant, which switches off TenantScope so operator tooling and jobs can
 * read across tenants — and a tenant owner or admin reaching a request in
 * that state also switches off Conversation::scopeVisibleTo, since it doesn't
 * narrow for full-access users. Those two correct behaviours compose into a
 * cross-tenant read. Tenant users therefore have no business on the central
 * domain at all, and are refused here.
 */
class EnsureUserBelongsToTenant
{
    /** @param  TenantContext  $context  the tenant this request resolved to, if any */
    public function __construct(protected TenantContext $context) {}

    /**
     * Refuses a request whose user does not belong to the resolved tenant —
     * including a tenant-bound user reaching a request with no tenant at all.
     *
     * That last case is the one that matters: it is half of the fix for the
     * central-domain leak, where a tenant admin on the central domain
     * satisfied both an unscoped TenantScope and an unnarrowed visibility
     * scope and saw every tenant's conversations.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        if ($this->context->check()) {
            if ($user->tenant_id !== $this->context->id()) {
                abort(403, 'This account does not belong to the current tenant.');
            }
        } elseif ($user->tenant_id !== null) {
            abort(403, 'This account belongs to a tenant and cannot be used here.');
        }

        return $next($request);
    }
}
