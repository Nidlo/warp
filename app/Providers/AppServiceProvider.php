<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Media\ImageKitService;
use Illuminate\Support\ServiceProvider;
use ImageKit\ImageKit;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ImageKitService::class, function ($app): ImageKitService {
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
        //
    }
}
