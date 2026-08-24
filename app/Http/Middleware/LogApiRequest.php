<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class LogApiRequest
{
    /**
     * Passes the request straight through. The logging happens in terminate(),
     * after the response has gone out.
     */
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    /**
     * Runs after the response has been sent (see Application::handleRequest),
     * so it doesn't add latency and the final status code is available.
     */
    public function terminate(Request $request, Response $response): void
    {
        Log::channel('api')->info(sprintf('%s %s', $request->method(), $request->path()), [
            'status' => $response->getStatusCode(),
            'ip' => $request->ip(),
            'user' => $request->user()?->only(['id', 'email']),
        ]);
    }
}
