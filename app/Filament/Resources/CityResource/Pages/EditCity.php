<?php

declare(strict_types=1);

namespace App\Filament\Resources\CityResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\CityResource;
use App\Models\City;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditCity extends EditRecord
{
    use LogsAdminActions;

    protected static string $resource = CityResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->after(function (): void {
                /** @var City $record */
                $record = $this->record;
                $this->logAdminAction('city.deleted', $record, [
                    'name' => $record->name,
                    'country_code' => $record->country_code,
                ]);
            }),
        ];
    }

    protected function afterSave(): void
    {
        /** @var City $record */
        $record = $this->record;
        $changes = $record->getChanges();

        $this->logAdminAction('city.updated', $record, [
            'name' => $record->name,
            'changed' => array_keys($changes),
        ]);
    }
}
