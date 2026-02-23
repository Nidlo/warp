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
            $imageKit = new ImageKit(
                publicKey: config('imagekit.public_key'),
                privateKey: config('imagekit.private_key'),
                urlEndPoint: config('imagekit.url_endpoint'),
            );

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
