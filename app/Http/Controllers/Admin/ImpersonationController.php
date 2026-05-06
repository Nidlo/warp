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
 * QA-AD-USER-012 — Audit-logged user impersonation. Replaces ssh+tinker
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

    /**
     * Bypass the redirect() helper: under a Livewire request (Filament
     * Action path) the helper returns Livewire's Redirector — which is NOT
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
        ]);

        $admin->impersonate($user);

        FilamentNotification::make()
            ->title("Now acting as {$user->getFilamentName()}")
            ->body('Visit /admin/impersonate-stop on the backend to return to your admin session.')
            ->warning()
            ->send();

        // Land on the Next.js PWA — the same Sanctum SPA session cookie is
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

        session()->forget([self::SESSION_STARTED_KEY, self::SESSION_TARGET_KEY]);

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
