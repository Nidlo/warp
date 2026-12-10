<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * QA-AD-USER-012 - When an admin impersonates a regular user and that
 * session lands back on /admin/*, Filament's Authenticate middleware
 * 403s on canAccessPanel(). Catch the case earlier and redirect to the
 * stop endpoint so a single click recovers the admin session, instead
 * of leaving the operator stuck on a forbidden page.
 *
 * Runs BEFORE Filament's Authenticate so the impersonated user never
 * trips the 403. Exempts the stop endpoint itself (otherwise we'd loop).
 */
class RedirectImpersonatedFromAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        if ($user === null || ! $user->isImpersonated()) {
            return $next($request);
        }

        $path = '/'.ltrim($request->path(), '/');
        if ($path === '/admin/impersonate-stop' || str_starts_with($path, '/livewire/')) {
            return $next($request);
        }

        return new RedirectResponse('/admin/impersonate-stop');
    }
}
