<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Payment\MoolreService;
use App\Services\Payment\PaymentGatewayManager;
use App\Services\Payment\PaystackService;
use Illuminate\Support\ServiceProvider;

class PaymentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PaystackService::class, function () {
            return new PaystackService(
                secretKey: (string) config('paystack.secret_key'),
                baseUrl: (string) config('paystack.base_url'),
            );
        });

        $this->app->singleton(MoolreService::class, function () {
            return new MoolreService(
                apiUser: (string) config('moolre.api_user'),
                publicKey: (string) config('moolre.public_key'),
                secretKey: (string) config('moolre.secret_key'),
                accountNumber: (string) config('moolre.account_number'),
                baseUrl: (string) config('moolre.base_url'),
                channels: (array) config('moolre.channels', []),
            );
        });

        $this->app->singleton(PaymentGatewayManager::class, function ($app) {
            return new PaymentGatewayManager(
                moolre: $app->make(MoolreService::class),
                paystack: $app->make(PaystackService::class),
            );
        });
    }
}
