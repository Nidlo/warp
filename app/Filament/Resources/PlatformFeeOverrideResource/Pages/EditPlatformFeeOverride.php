<?php

declare(strict_types=1);

namespace App\Filament\Resources\PlatformFeeOverrideResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\PlatformFeeOverrideResource;
use App\Models\PlatformFeeOverride;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;

class EditPlatformFeeOverride extends EditRecord
{
    use LogsAdminActions;

    protected static string $resource = PlatformFeeOverrideResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->after(function (): void {
                /** @var PlatformFeeOverride $record */
                $record = $this->record;
                $this->logAdminAction('fee_override.deleted', $record, [
                    'designer_id' => $record->designer_id,
                ]);
            }),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['set_by'] = Auth::id();

        return $data;
    }

    protected function afterSave(): void
    {
        /** @var PlatformFeeOverride $record */
        $record = $this->record;

        $this->logAdminAction('fee_override.updated', $record, [
            'designer_id' => $record->designer_id,
            'rate' => $record->rate,
            'reason' => $record->reason,
        ]);
    }
}
