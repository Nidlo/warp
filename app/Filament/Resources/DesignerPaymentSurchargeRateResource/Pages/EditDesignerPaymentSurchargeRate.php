<?php

declare(strict_types=1);

namespace App\Filament\Resources\DesignerPaymentSurchargeRateResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\DesignerPaymentSurchargeRateResource;
use App\Models\DesignerPaymentSurchargeRate;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditDesignerPaymentSurchargeRate extends EditRecord
{
    use LogsAdminActions;

    protected static string $resource = DesignerPaymentSurchargeRateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->after(function (): void {
                /** @var DesignerPaymentSurchargeRate $record */
                $record = $this->record;
                $this->logAdminAction('designer_payment_surcharge_rate.deleted', $record, [
                    'designer_id' => $record->designer_id,
                ]);
            }),
        ];
    }

    protected function afterSave(): void
    {
        /** @var DesignerPaymentSurchargeRate $record */
        $record = $this->record;

        $this->logAdminAction('designer_payment_surcharge_rate.updated', $record, [
            'designer_id' => $record->designer_id,
            'nidlo_margin_bps' => $record->nidlo_margin_bps,
            'nidlo_margin_cap_pesewas' => $record->nidlo_margin_cap_pesewas,
        ]);
    }
}
