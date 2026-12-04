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

        // There is no Laravel login page: React shows it. Without this, a signed-out
        // request that doesn't ask for JSON (an address typed into the browser) makes
        // Laravel build a redirect to route('login'), which doesn't exist, and crash
        // with a 500. Returning null means "no redirect", so it becomes a 401 JSON.
        $middleware->redirectGuestsTo(fn () => null);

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
