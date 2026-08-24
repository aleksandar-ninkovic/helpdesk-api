<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the inbound mail endpoint with a shared secret.
 *
 * The endpoint has to be public — a mail provider can't authenticate as a
 * user — so this is the only thing standing between the internet and the
 * ability to inject messages into any tenant's conversations.
 *
 * An unset secret refuses everything rather than allowing everything, so an
 * environment that hasn't been configured fails closed.
 */
class VerifyInboundMailSecret
{
    /**
     * Guards the inbound-mail webhook with a shared secret.
     *
     * That route is necessarily unauthenticated and on the central domain — a
     * provider posts every tenant's mail to one URL and knows nothing about
     * subdomains — so this stands in for a session. Compared in constant time,
     * because a timing-variable compare on a fixed secret is a slow leak of it.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $expected = config('mail_ingestion.secret');

        abort_if(blank($expected), 503, 'Inbound mail is not configured.');

        // hash_equals rather than ===, so a wrong secret takes the same time
        // to reject however much of it was right.
        abort_unless(
            hash_equals($expected, (string) $request->header('X-Inbound-Secret')),
            401,
        );

        return $next($request);
    }
}
