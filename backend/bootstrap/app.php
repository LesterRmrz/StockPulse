<?php

use App\Http\Middleware\EnsureUserHasRole;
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
    // Private channel rules (routes/channels.php) and the route browsers use to
    // join them: POST /api/broadcasting/auth. Under /api with Sanctum, so it uses
    // the same session cookie as every other API call.
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Sanctum SPA mode: requests coming from our own frontend (the domains in
        // SANCTUM_STATEFUL_DOMAINS) get a session cookie + CSRF protection on /api
        // routes, so the React app logs in with a normal cookie, no tokens to store.
        $middleware->statefulApi();

        // Use as ->middleware('role:admin,manager') on a route.
        $middleware->alias([
            'role' => EnsureUserHasRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
