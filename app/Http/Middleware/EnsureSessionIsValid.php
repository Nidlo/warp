<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs the request out when its session predates a "sign out everywhere"
 * (the user's session_generation moved on) or the account is suspended.
 * Session stores differ per environment (redis, database, array), so
 * revocation is a counter on the user rather than deleting stored sessions.
 * The request then continues as a guest, and guarded fields answer
 * "Unauthenticated" exactly as for an expired session.
 */
class EnsureSessionIsValid
{
    public const GENERATION_KEY = 'auth_session_generation';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && ($user->isSuspended() || $this->sessionIsRevoked($request, $user))) {
            $this->signOut($request, $user);
        }

        $this->checkAdminSession($request);

        return $next($request);
    }

    /**
     * The admin panel signs in on its own guard, so its session is checked
     * the same way: a revoked or suspended admin is signed out.
     */
    private function checkAdminSession(Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $admin = Auth::guard('admin')->user();
        if (! $admin instanceof User) {
            return;
        }

        $revoked = (int) $request->session()->get(self::GENERATION_KEY, 0) !== (int) $admin->session_generation;
        if ($admin->isSuspended() || $revoked) {
            Auth::guard('admin')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }

    private function sessionIsRevoked(Request $request, User $user): bool
    {
        if (! $request->hasSession() || ! Auth::guard('web')->check()) {
            return false;
        }

        return (int) $request->session()->get(self::GENERATION_KEY, 0) !== (int) $user->session_generation;
    }

    private function signOut(Request $request, User $user): void
    {
        $token = $user->currentAccessToken();
        if ($token !== null && method_exists($token, 'delete')) {
            $token->delete();
        }

        if ($request->hasSession() && Auth::guard('web')->check()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        Auth::forgetGuards();
    }
}
