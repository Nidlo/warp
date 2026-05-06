<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * QA-AD-AUTH-008 — Admin-panel-only inactivity timeout. Stamps
 * `admin_last_activity_at` in the session on every authenticated panel
 * request and forces a re-login if the stamp is older than the configured
 * idle window (default 30 min). Independent of `session.lifetime` so the
 * client PWA's session UX is unaffected.
 *
 * Excluded paths: login/logout (so the admin can complete those flows
 * without bouncing) and Livewire's update endpoint (so background polls
 * don't immediately flip an already-expired session into a redirect loop
 * — the next regular GET will catch it).
 */
class ForceAdminReauth
{
    private const SESSION_KEY = 'admin_last_activity_at';

    private const IDLE_MINUTES = 30;

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() === null) {
            return $next($request);
        }

        if ($this->isExemptPath($request)) {
            return $next($request);
        }

        $session = $request->session();
        $lastActivity = $session->get(self::SESSION_KEY);
        $now = now()->getTimestamp();

        if (is_int($lastActivity) && ($now - $lastActivity) > self::IDLE_MINUTES * 60) {
            Filament::auth()->logout();
            $session->invalidate();
            $session->regenerateToken();

            Notification::make()
                ->title('Session expired')
                ->body('You were idle for over '.self::IDLE_MINUTES.' minutes. Log in again to continue.')
                ->warning()
                ->send();

            return redirect()->to('/admin/login');
        }

        $session->put(self::SESSION_KEY, $now);

        return $next($request);
    }

    private function isExemptPath(Request $request): bool
    {
        $path = '/'.ltrim($request->path(), '/');

        return $path === '/admin/login'
            || str_starts_with($path, '/admin/logout')
            || str_starts_with($path, '/admin/password-reset')
            || str_starts_with($path, '/livewire/');
    }
}
