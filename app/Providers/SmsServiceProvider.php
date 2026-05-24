<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\SystemSetting;
use App\Services\Sms\SmsGatewayResolver;
use App\Services\Sms\SmsService;
use Illuminate\Support\ServiceProvider;

class SmsServiceProvider extends ServiceProvider
{
    /**
     * Defaults preserve the pre-admin-switch behaviour: Arkesel primary,
     * Hubtel failover. Admin can change either to Moolre (or set the
     * failover to "none") via the System -> SMS gateways Filament page,
     * persisted as `sms.primary` / `sms.failover` rows in SystemSetting.
     */
    private const DEFAULT_PRIMARY = 'arkesel';

    private const DEFAULT_FAILOVER = 'hubtel';

    public function register(): void
    {
        $this->app->singleton(SmsGatewayResolver::class);

        $this->app->singleton(SmsService::class, function ($app) {
            $resolver = $app->make(SmsGatewayResolver::class);

            $primaryName = (string) SystemSetting::get('sms.primary', self::DEFAULT_PRIMARY);
            $failoverName = (string) SystemSetting::get('sms.failover', self::DEFAULT_FAILOVER);

            return new SmsService(
                primary: $resolver->resolve($primaryName),
                failover: $resolver->resolve($failoverName),
            );
        });
    }
}
