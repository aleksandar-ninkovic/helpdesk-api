<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a deactivated account mid-session.
 *
 * Login already refuses them, but that only covers new sessions. Without this,
 * deactivating someone who is currently signed in would have no effect until
 * their session happened to expire — which is not what an admin clicking
 * "deactivate" means, particularly when the reason is urgent.
 */
class EnsureUserIsActive
{
    /**
     * Refuses every request from an account deactivated since it signed in.
     *
     * A 403 rather than a logout: the session is left alone, and the answer is
     * the same on every request until someone reactivates them. Checked here
     * rather than only at login, so revoking access takes effect at once
     * instead of whenever the session happens to expire.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && ! $user->isActive()) {
            abort(403, 'This account has been deactivated.');
        }

        return $next($request);
    }
}
