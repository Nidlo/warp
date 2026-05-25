<?php

declare(strict_types=1);

namespace App\Filament\Resources\DesignerPaymentSurchargeRateResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\DesignerPaymentSurchargeRateResource;
use App\Models\DesignerPaymentSurchargeRate;
use Filament\Resources\Pages\CreateRecord;

class CreateDesignerPaymentSurchargeRate extends CreateRecord
{
    use LogsAdminActions;

    protected static string $resource = DesignerPaymentSurchargeRateResource::class;

    protected function afterCreate(): void
    {
        /** @var DesignerPaymentSurchargeRate $record */
        $record = $this->record;

        $this->logAdminAction('designer_payment_surcharge_rate.created', $record, [
            'designer_id' => $record->designer_id,
            'nidlo_margin_bps' => $record->nidlo_margin_bps,
            'nidlo_margin_cap_pesewas' => $record->nidlo_margin_cap_pesewas,
        ]);
    }
}
