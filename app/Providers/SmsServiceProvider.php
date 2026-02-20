<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Sms\ArkeselSmsGateway;
use App\Services\Sms\HubtelSmsGateway;
use App\Services\Sms\SmsService;
use Illuminate\Support\ServiceProvider;

class SmsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SmsService::class, function () {
            $primary = new ArkeselSmsGateway(
                apiKey: (string) config('services.arkesel.api_key'),
                senderId: (string) config('services.arkesel.sender_id'),
            );

            $failover = new HubtelSmsGateway(
                clientId: (string) config('services.hubtel.client_id'),
                clientSecret: (string) config('services.hubtel.client_secret'),
                senderId: (string) config('services.hubtel.sender_id'),
            );

            return new SmsService(primary: $primary, failover: $failover);
        });
    }
}
