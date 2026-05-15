<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate as FilamentAuthenticate;
use Filament\Models\Contracts\FilamentUser;
use Illuminate\Auth\AuthenticationException;

/**
 * Drop-in replacement for Filament's Authenticate that converts the hard
 * "authenticated but cannot access the panel" 403 into a clean logout +
 * redirect to the login page.
 *
 * Why subclass instead of a separate middleware: Laravel's middleware
 * priority hoists Illuminate\Auth\Middleware\Authenticate (Filament's
 * parent) ahead of any sibling middleware regardless of authMiddleware
 * array order, so a "run before Authenticate" middleware never wins the
 * race. Overriding the exact method that throws the 403 is the only
 * robust hook.
 *
 * Authorization is NOT weakened: a user who fails canAccessPanel() still
 * does not get in. We only change the FAILURE from a dead-end 403 (which
 * a stale cross-environment session could only escape via a manual
 * cookie wipe) to a logout + bounce to login. The not-logged-in and
 * can-access cases are delegated untouched to the parent.
 */
class GracefulPanelAuthenticate extends FilamentAuthenticate
{
    /**
     * @param  \Illuminate\Http\Request  $request
     * @param  array<string>  $guards
     *
     * @throws AuthenticationException
     */
    protected function authenticate($request, array $guards): void
    {
        $guard = Filament::auth();

        if ($guard->check()) {
            $user = $guard->user();
            $panel = Filament::getCurrentPanel();

            if (
                $user instanceof FilamentUser
                && $panel !== null
                && ! $user->canAccessPanel($panel)
            ) {
                $guard->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                // Reuse Laravel's auth-redirect machinery: an
                // AuthenticationException with an explicit redirectTo is
                // converted to a 302 to the login page by the framework
                // exception handler, exactly like the not-logged-in path.
                throw new AuthenticationException(
                    'Your admin session could not be verified for this environment.',
                    $guards,
                    Filament::getLoginUrl(),
                );
            }
        }

        // Not logged in -> parent emits the standard unauthenticated
        // redirect. Logged in + can access -> parent runs its normal
        // shouldUse() + (re-)assertion without aborting. Untouched.
        parent::authenticate($request, $guards);
    }
}
