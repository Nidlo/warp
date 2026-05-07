<?php

declare(strict_types=1);

namespace App\Providers;

use App\Console\Commands\MakeFilamentUserCommand;
use App\Models\User;
use App\Policies\RolePolicy;
use App\Services\Media\ImageKitService;
use App\Services\Notification\FcmService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use ImageKit\ImageKit;
use Kreait\Firebase\Contract\Messaging;
use Spatie\Permission\Models\Role;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(FcmService::class, function (): FcmService {
            try {
                $messaging = app(Messaging::class);
            } catch (\Throwable) {
                // Firebase not configured — FcmService will gracefully skip sends
                $messaging = null;
            }

            return new FcmService($messaging);
        });

        $this->app->singleton(ImageKitService::class, function (): ImageKitService {
            $publicKey = config('imagekit.public_key');
            $privateKey = config('imagekit.private_key');
            $urlEndpoint = config('imagekit.url_endpoint');

            if (empty($publicKey) || empty($privateKey)) {
                // Return service with null SDK — uploads will fail gracefully in dev
                return new ImageKitService(null);
            }

            $imageKit = new ImageKit($publicKey, $privateKey, $urlEndpoint);

            return new ImageKitService($imageKit);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // QA-BE-SEC-019 — N+1 detector on every non-prod env. Fails fast
        // in tests / dev when an iterable accesses a relationship that
        // wasn't eager-loaded; production keeps lazy-loading on so a
        // missed `with(...)` doesn't 500 a real user. Sentry still
        // catches anything that slips through in prod.
        Model::preventLazyLoading(! app()->isProduction());

        // super-admin bypasses all permission checks
        Gate::before(function (User $user, string $ability): ?bool {
            return $user->hasRole('super-admin') ? true : null;
        });

        // Spatie\Permission\Models\Role lives outside App\Models, so Laravel's
        // policy auto-discovery can't map it to App\Policies\RolePolicy.
        Gate::policy(Role::class, RolePolicy::class);

        // Override Filament's make:filament-user with our role-prompting variant.
        if ($this->app->runningInConsole()) {
            $this->commands([MakeFilamentUserCommand::class]);
        }

        // QA-AD-OPS-003 — Panel-wide 60/min/IP throttle for /admin/*. Sensitive
        // Actions (refund, payout-retry, hard-delete, etc.) inherit this limit;
        // they don't need a tighter per-Action throttle because Policy + super-
        // admin gating already filters callers. Login throttle is separate
        // (Filament's built-in $this->rateLimit(5) on Login::authenticate).
        RateLimiter::for('admin-panel', fn (Request $request) => Limit::perMinute(60)->by(
            $request->user()?->getAuthIdentifier() ?? $request->ip(),
        ));
    }
}
