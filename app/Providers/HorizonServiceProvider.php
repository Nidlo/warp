<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

/**
 * Horizon lives under /admin/horizon so it shares the admin session cookie
 * and IP allowlist. Only an active admin signed in on the admin guard with
 * system-settings access may open it, in every environment: job payloads
 * can carry user data.
 */
class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    protected function authorization(): void
    {
        $this->gate();

        Horizon::auth(fn (): bool => Gate::forUser(Auth::guard('admin')->user())->allows('viewHorizon'));
    }

    protected function gate(): void
    {
        Gate::define('viewHorizon', fn (?User $user = null): bool => $user !== null
            && ! $user->isSuspended()
            && $user->can('settings.view'));
    }
}
