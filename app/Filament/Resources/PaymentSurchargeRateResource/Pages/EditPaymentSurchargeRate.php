<?php

declare(strict_types=1);

namespace App\Filament\Resources\PaymentSurchargeRateResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\PaymentSurchargeRateResource;
use App\Models\PaymentSurchargeRate;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Cache;

class EditPaymentSurchargeRate extends EditRecord
{
    use LogsAdminActions;

    protected static string $resource = PaymentSurchargeRateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->after(function (): void {
                /** @var PaymentSurchargeRate $record */
                $record = $this->record;
                Cache::forget('payment_surcharge_rate:'.$record->country_code);
                Cache::forget('payment_surcharge_rate_disabled:'.$record->country_code);
                $this->logAdminAction('payment_surcharge_rate.deleted', $record, [
                    'country_code' => $record->country_code,
                ]);
            }),
        ];
    }

    protected function afterSave(): void
    {
        /** @var PaymentSurchargeRate $record */
        $record = $this->record;

        Cache::forget('payment_surcharge_rate:'.$record->country_code);
        Cache::forget('payment_surcharge_rate_disabled:'.$record->country_code);

        $this->logAdminAction('payment_surcharge_rate.updated', $record, [
            'country_code' => $record->country_code,
            'nidlo_margin_bps' => $record->nidlo_margin_bps,
            'nidlo_margin_cap_pesewas' => $record->nidlo_margin_cap_pesewas,
            'is_active' => $record->is_active,
        ]);
    }
}
