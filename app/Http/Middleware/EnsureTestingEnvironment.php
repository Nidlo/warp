<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers 404 outside APP_ENV=testing. Second guard for the e2e helper
 * routes, which are also only registered in the testing environment.
 */
class EnsureTestingEnvironment
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(app()->environment('testing'), 404);

        return $next($request);
    }
}
