<?php

declare(strict_types=1);

namespace App\Filament\Resources\DesignerPaymentSurchargeRateResource\Pages;

use App\Filament\Resources\DesignerPaymentSurchargeRateResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListDesignerPaymentSurchargeRates extends ListRecords
{
    protected static string $resource = DesignerPaymentSurchargeRateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
