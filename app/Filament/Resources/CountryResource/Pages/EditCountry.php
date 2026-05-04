<?php

declare(strict_types=1);

namespace App\Filament\Resources\CountryResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\CountryResource;
use App\Models\Country;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditCountry extends EditRecord
{
    use LogsAdminActions;

    protected static string $resource = CountryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->after(function (): void {
                /** @var Country $record */
                $record = $this->record;
                $this->logAdminAction('country.deleted', $record, [
                    'iso2' => $record->iso2,
                    'name' => $record->name,
                ]);
            }),
        ];
    }

    protected function afterSave(): void
    {
        /** @var Country $record */
        $record = $this->record;
        $changes = $record->getChanges();

        $this->logAdminAction('country.updated', $record, [
            'iso2' => $record->iso2,
            'changed' => array_keys($changes),
        ]);
    }
}
