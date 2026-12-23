<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        // Custom health route registered in routes/web.php - see HealthController.
        // (Laravel's default `health: '/up'` returns a 1.8KB HTML page that
        // leaks the app name; we serve lean JSON instead.)
        then: function (): void {
            if (app()->environment('testing')) {
                \Illuminate\Support\Facades\Route::group([], base_path('routes/testing.php'));
            }
        },
    )
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        // Start the app session for requests from the PWA (as GraphQL does)
        // so channel auth sees the signed-in user from the session cookie.
        ['middleware' => [\App\Http\Middleware\StatefulFrontendRequests::class, 'auth:sanctum']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Exclude GraphQL, broadcasting and the signed unsubscribe POST from CSRF verification.
        // GraphQL is protected by CORS + SameSite cookies + @guard directive.
        // Broadcasting auth uses session cookies directly.
        $middleware->validateCsrfTokens(except: [
            'graphql',
            'graphql/*',
            'broadcasting/auth',
            '__testing/*',
            'notifications/unsubscribe/*',
        ]);

        $middleware->prependToGroup('web', \App\Http\Middleware\UseAdminSessionCookie::class);
        $middleware->redirectGuestsTo(fn (\Illuminate\Http\Request $request): string => $request->is('admin', 'admin/*')
            ? '/admin/login'
            : (string) config('app.frontend_url'));
        $middleware->appendToGroup('web', \App\Http\Middleware\EnsureSessionIsValid::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
