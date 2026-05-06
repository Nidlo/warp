<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Filament\Notifications\Notification;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * QA-AD-AUTH-004 — Hard 2FA gate for super-admin + finance roles. Admins
 * with these roles who haven't enrolled are bounced to /admin/profile/2fa
 * (the only path they can reach besides /admin/logout) until they finish
 * enrollment. Support + moderator are NOT enforced (recommended only).
 */
class EnforceTwoFactor
{
    /**
     * Roles for which 2FA is mandatory. Other admin roles see a banner /
     * userMenu link suggesting enrollment, but can still operate without it.
     */
    private const ENFORCED_ROLES = ['super-admin', 'finance'];

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        if ($user === null || $user->hasTwoFactorEnabled()) {
            return $next($request);
        }

        if (! $user->hasRole(self::ENFORCED_ROLES)) {
            return $next($request);
        }

        if ($this->isExemptPath($request)) {
            return $next($request);
        }

        Notification::make()
            ->title('Two-factor authentication required')
            ->body('Your role requires 2FA. Set it up to continue.')
            ->danger()
            ->send();

        return redirect()->to('/admin/profile/2fa');
    }

    private function isExemptPath(Request $request): bool
    {
        $path = '/'.ltrim($request->path(), '/');

        return $path === '/admin/profile/2fa'
            || str_starts_with($path, '/admin/logout')
            || $path === '/admin/livewire/update'
            || str_starts_with($path, '/livewire/');
    }
}
