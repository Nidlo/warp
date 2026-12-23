<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives the admin panel its own session cookie. Runs before the session
 * starts. Admin pages live under /admin and their Livewire requests under
 * /livewire (Livewire serves only the admin panel; the app is Next.js), so
 * those paths read and write the admin cookie and everything else keeps
 * the app's cookie.
 */
class UseAdminSessionCookie
{
    public function handle(Request $request, Closure $next): Response
    {
        if (self::isAdminRequest($request)) {
            config(['session.cookie' => self::cookieName()]);
        }

        return $next($request);
    }

    public static function isAdminRequest(Request $request): bool
    {
        return $request->is('admin', 'admin/*', 'livewire/*');
    }

    public static function cookieName(): string
    {
        return config('session.cookie').'_admin';
    }
}
