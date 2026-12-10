<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Concerns\LogsAdminActions;
use App\Http\Controllers\Controller;
use App\Models\User;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * QA-AD-USER-012 - Audit-logged user impersonation. Replaces ssh+tinker
 * for reproducing user-only bugs. Super-admin only; cannot impersonate
 * self, other admins, or deactivated users. The session stamps
 * `impersonation_started_at` so the stop handler can compute elapsed
 * minutes for the audit trail.
 */
final class ImpersonationController extends Controller
{
    use LogsAdminActions;

    private const SESSION_STARTED_KEY = 'impersonation_started_at';

    private const SESSION_TARGET_KEY = 'impersonation_target_id';

    private const SESSION_ADMIN_EMAIL_KEY = 'impersonation_admin_email';

    /**
     * Bypass the redirect() helper: under a Livewire request (Filament
     * Action path) the helper returns Livewire's Redirector - which is NOT
     * a Symfony Response, and whose ->to() returns itself for chaining,
     * not a RedirectResponse. Construct a plain RedirectResponse directly
     * so both invocation paths (HTTP route + Livewire action) get the
     * same concrete type.
     */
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

        $this->logAdminAction('admin.impersonation_started', $user, [
            'target_id' => $user->id,
            'target_email' => $user->email,
        ]);

        session([
            self::SESSION_STARTED_KEY => now()->getTimestamp(),
            self::SESSION_TARGET_KEY => $user->id,
            // Stash the admin's email so the FE banner can show "return as
            // <admin>" without exposing the admin's id beyond what the
            // session already carries (impersonator id is in the lab404
            // session keys).
            self::SESSION_ADMIN_EMAIL_KEY => $admin->email,
        ]);

        $admin->impersonate($user);

        // CRITICAL: lab404's take() does quietLogin() which DOESN'T update
        // the session's password_hash_<guard> key. AuthenticateSession
        // (in our middleware chain) compares that key against the current
        // user's getAuthPassword() on every request - a mismatch fires
        // logoutCurrentDevice(), which in turn invalidates the session and
        // produces a 419 "page expired" on the next form post. Sync the
        // hash to the impersonated user so the next request validates.
        session()->put(
            'password_hash_'.config('auth.defaults.guard'),
            $user->getAuthPassword(),
        );

        FilamentNotification::make()
            ->title("Now acting as {$user->getFilamentName()}")
            ->body('A banner appears on the PWA with a Stop-impersonating button. Or visit /admin/impersonate-stop on the backend.')
            ->warning()
            ->send();

        // Land on the Next.js PWA - the same Sanctum SPA session cookie is
        // honoured by the frontend, so it'll render as the impersonated user
        // without any frontend code change.
        return new RedirectResponse((string) config('app.frontend_url'));
    }

    public function stop(): RedirectResponse
    {
        /** @var User|null $current */
        $current = Auth::user();

        if ($current === null || ! $current->isImpersonated()) {
            return new RedirectResponse('/admin');
        }

        $startedAt = (int) session(self::SESSION_STARTED_KEY, 0);
        $targetId = (string) session(self::SESSION_TARGET_KEY, '');
        $elapsedMinutes = $startedAt > 0
            ? (int) round((now()->getTimestamp() - $startedAt) / 60)
            : 0;

        // Snapshot the target before leaveImpersonation switches the session
        // back to the admin (Auth::user() will then be the admin).
        $targetEmail = $current->email;
        $targetName = $current->getFilamentName();

        $current->leaveImpersonation();

        session()->forget([
            self::SESSION_STARTED_KEY,
            self::SESSION_TARGET_KEY,
            self::SESSION_ADMIN_EMAIL_KEY,
        ]);

        // Mirror the start-side hash sync: lab404's leave() restores the
        // admin via quietLogin() but doesn't touch password_hash_<guard>.
        // Re-sync to the now-current user (the admin) so the next request
        // doesn't trip AuthenticateSession.
        if (Auth::check()) {
            session()->put(
                'password_hash_'.config('auth.defaults.guard'),
                Auth::user()->getAuthPassword(),
            );
        }

        $this->logAdminAction('admin.impersonation_stopped', null, [
            'target_id' => $targetId,
            'target_email' => $targetEmail,
            'elapsed_minutes' => $elapsedMinutes,
        ]);

        FilamentNotification::make()
            ->title("Stopped impersonating {$targetName}")
            ->body("Session lasted {$elapsedMinutes} minute(s). Audit-logged.")
            ->success()
            ->send();

        return new RedirectResponse('/admin');
    }
}
