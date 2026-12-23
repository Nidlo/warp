<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Http\Middleware\EnsureSessionIsValid;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Session;

/**
 * Records which session generation a browser session was opened under, so
 * EnsureSessionIsValid can reject it once the user signs out everywhere.
 * Covers app logins (OTP, social, impersonation) and admin panel logins.
 */
class StampSessionLogin
{
    public function handle(Login $event): void
    {
        if (! in_array($event->guard, ['web', 'admin'], true) || ! $event->user instanceof User) {
            return;
        }

        Session::put(EnsureSessionIsValid::GENERATION_KEY, $event->user->session_generation);
    }
}
