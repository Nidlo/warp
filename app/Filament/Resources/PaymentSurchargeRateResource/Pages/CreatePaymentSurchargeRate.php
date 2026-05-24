<?php

declare(strict_types=1);

namespace App\Filament\Resources\PaymentSurchargeRateResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\PaymentSurchargeRateResource;
use App\Models\PaymentSurchargeRate;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Cache;

class CreatePaymentSurchargeRate extends CreateRecord
{
    use LogsAdminActions;

    protected static string $resource = PaymentSurchargeRateResource::class;

    protected function afterCreate(): void
    {
        /** @var PaymentSurchargeRate $record */
        $record = $this->record;

        // SurchargeService caches the country row for 5 min keyed
        // on the code; flush so the new rate takes effect immediately.
        Cache::forget('payment_surcharge_rate:'.$record->country_code);
        Cache::forget('payment_surcharge_rate_disabled:'.$record->country_code);

        $this->logAdminAction('payment_surcharge_rate.created', $record, [
            'country_code' => $record->country_code,
            'nidlo_margin_bps' => $record->nidlo_margin_bps,
            'nidlo_margin_cap_pesewas' => $record->nidlo_margin_cap_pesewas,
            'is_active' => $record->is_active,
        ]);
    }
}
