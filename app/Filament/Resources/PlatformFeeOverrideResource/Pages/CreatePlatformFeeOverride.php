<?php

declare(strict_types=1);

namespace App\Filament\Resources\PlatformFeeOverrideResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\PlatformFeeOverrideResource;
use App\Models\PlatformFeeOverride;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;

class CreatePlatformFeeOverride extends CreateRecord
{
    use LogsAdminActions;

    protected static string $resource = PlatformFeeOverrideResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['set_by'] = Auth::id();

        return $data;
    }

    protected function afterCreate(): void
    {
        /** @var PlatformFeeOverride $record */
        $record = $this->record;

        $this->logAdminAction('fee_override.created', $record, [
            'designer_id' => $record->designer_id,
            'rate' => $record->rate,
            'reason' => $record->reason,
        ]);
    }
}
