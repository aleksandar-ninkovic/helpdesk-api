<?php

use App\Http\Middleware\EnsureUserBelongsToTenant;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\LogApiRequest;
use App\Http\Middleware\ResolveTenant;
use App\Http\Middleware\TouchLastSeen;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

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

        // Prepended last so it lands ahead of Sanctum's stateful middleware:
        // the tenant has to be resolved before anything touches the session
        // guard, since TenantScope is what keeps a foreign tenant's user from
        // resolving at all.
        $middleware->prependToGroup('api', ResolveTenant::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
