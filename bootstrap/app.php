<?php

use App\Http\Middleware\EnsureUserBelongsToTenant;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\LogApiRequest;
use App\Http\Middleware\ResolveTenant;
use App\Http\Middleware\TouchLastSeen;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->statefulApi();

        $middleware->api(append: [
            EnsureUserBelongsToTenant::class,
            EnsureUserIsActive::class,
            TouchLastSeen::class,
            LogApiRequest::class,
        ]);

        // Two halves of the same problem, and both are needed.
        //
        // This one stops the auth middleware trying to redirect a guest to a
        // `login` route. There isn't one — this is an API, and the login
        // screen belongs to a separate SPA — so the attempt throws
        // RouteNotFoundException from inside the middleware, before any
        // exception handler is reached. That is why rendering alone doesn't
        // fix it.
        $middleware->redirectGuestsTo(fn () => null);

        // Prepended last so it lands ahead of Sanctum's stateful middleware:
        // the tenant has to be resolved before anything touches the session
        // guard, since TenantScope is what keeps a foreign tenant's user from
        // resolving at all.
        $middleware->prependToGroup('api', ResolveTenant::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Everything under /api answers JSON, including to a plain browser
        // navigation that sends no Accept: application/json.
        //
        // Laravel decides between a JSON error and a redirect by asking the
        // request whether it expects JSON. A navigation doesn't, so an
        // unauthenticated one is redirected to a `login` route — which does
        // not exist here, because this is an API and the login screen belongs
        // to a separate SPA. The redirect fails to resolve and a missing
        // session surfaces as a 500.
        //
        // Attachment downloads are exactly that kind of navigation: a link
        // clicked after a session expired. Answering 401 lets the SPA's
        // interceptor send the user to log in, as it does everywhere else.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson()
        );
    })->create();
