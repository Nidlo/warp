<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Concerns\LogsAdminActions;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Audit-logged impersonation for reproducing user-only bugs. Super-admin
 * only; never another admin or a suspended user.
 *
 * The admin panel and the app use separate sessions, so the admin's own
 * session is never switched. Start issues a single-use link valid for two
 * minutes; opening it signs the app's session in as the user with the
 * impersonation banner. Stop signs that app session out and leaves the
 * admin session alone.
 */
final class ImpersonationController extends Controller
{
    use LogsAdminActions;

    private const TOKEN_TTL_SECONDS = 120;

    private const SESSION_STARTED_KEY = 'impersonation_started_at';

    private const SESSION_ADMIN_EMAIL_KEY = 'impersonation_admin_email';

    public function start(User $user): RedirectResponse
    {
        /** @var User $admin */
        $admin = Auth::user();

        if (! $admin->canImpersonate()) {
            throw new HttpException(403, 'You do not have permission to impersonate users.');
        }

        if ($admin->getKey() === $user->getKey()) {
            throw new HttpException(422, 'You cannot impersonate yourself.');
        }

        if (! $user->canBeImpersonated()) {
            throw new HttpException(422, 'This user cannot be impersonated (admin role or deactivated).');
        }

        $token = Str::random(48);
        Cache::put(self::cacheKey($token), [
            'admin_id' => $admin->id,
            'admin_email' => $admin->email,
            'target_id' => $user->id,
        ], self::TOKEN_TTL_SECONDS);

        $this->logAdminAction('admin.impersonation_started', $user, [
            'target_id' => $user->id,
            'target_email' => $user->email,
        ]);

        return new RedirectResponse(URL::temporarySignedRoute(
            'impersonation.enter',
            now()->addSeconds(self::TOKEN_TTL_SECONDS),
            ['token' => $token],
        ));
    }

    public function enter(string $token): RedirectResponse
    {
        $grant = Cache::pull(self::cacheKey($token));
        $admin = is_array($grant) ? User::find($grant['admin_id']) : null;
        $target = is_array($grant) ? User::find($grant['target_id']) : null;

        if ($admin === null || $target === null || ! $admin->canImpersonate() || ! $target->canBeImpersonated()) {
            throw new HttpException(403, 'This impersonation link is no longer valid.');
        }

        Auth::guard('web')->login($target);
        session()->regenerate();
        session([
            (string) config('laravel-impersonate.session_key') => $admin->id,
            self::SESSION_STARTED_KEY => now()->getTimestamp(),
            self::SESSION_ADMIN_EMAIL_KEY => $grant['admin_email'],
        ]);

        return new RedirectResponse((string) config('app.frontend_url'));
    }

    public function stop(): RedirectResponse
    {
        /** @var User|null $current */
        $current = Auth::guard('web')->user();
        $adminId = session((string) config('laravel-impersonate.session_key'));

        if ($current === null || ! is_string($adminId)) {
            return new RedirectResponse((string) config('app.frontend_url'));
        }

        $startedAt = (int) session(self::SESSION_STARTED_KEY, 0);
        $elapsedMinutes = $startedAt > 0 ? (int) round((now()->getTimestamp() - $startedAt) / 60) : 0;

        Auth::guard('web')->logout();
        session()->invalidate();
        session()->regenerateToken();

        $this->logAdminAction('admin.impersonation_stopped', $current, [
            'target_id' => $current->id,
            'target_email' => $current->email,
            'elapsed_minutes' => $elapsedMinutes,
        ], $adminId);

        return new RedirectResponse(url('/admin/users/'.$current->id));
    }

    private static function cacheKey(string $token): string
    {
        return 'impersonation:'.hash('sha256', $token);
    }
}
