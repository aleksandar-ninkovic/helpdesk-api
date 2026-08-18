<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps users.last_seen_at roughly current.
 *
 * Roughly is the point. Writing on every request would put an UPDATE in front
 * of every read in the application, to maintain a column whose only consumer
 * asks questions like "how many people used this in March". Precision to the
 * second buys nothing and costs a write per request, so it is throttled to a
 * window instead.
 *
 * Written through the query builder rather than the model: this must not touch
 * updated_at or fire model events. An audit trail showing every user edited on
 * every request would be worse than useless.
 */
class TouchLastSeen
{
    /**
     * How stale the column may get. A tuning constant rather than config:
     * nothing about an environment makes a different answer right.
     */
    private const WINDOW_MINUTES = 5;

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && $this->isStale($user->last_seen_at)) {
            DB::table('users')
                ->where('id', $user->getKey())
                ->update(['last_seen_at' => now()]);
        }

        return $next($request);
    }

    private function isStale(mixed $lastSeen): bool
    {
        return $lastSeen === null
            || $lastSeen->lt(now()->subMinutes(self::WINDOW_MINUTES));
    }
}
