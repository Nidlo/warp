<?php

declare(strict_types=1);

namespace App\Providers;

use App\Console\Commands\MakeFilamentUserCommand;
use App\Models\User;
use App\Policies\RolePolicy;
use App\Services\Media\ImageKitService;
use App\Services\Notification\FcmService;
use Illuminate\Support\Facades\Gate;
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
    }
}
