<?php

declare(strict_types=1);

namespace App\Filament\Resources\PaymentSurchargeRateResource\Pages;

use App\Filament\Resources\PaymentSurchargeRateResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPaymentSurchargeRates extends ListRecords
{
    protected static string $resource = PaymentSurchargeRateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
