<?php

declare(strict_types=1);

namespace App\Filament\Resources\CountryResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\CountryResource;
use App\Models\Country;
use Filament\Resources\Pages\CreateRecord;

class CreateCountry extends CreateRecord
{
    use LogsAdminActions;

    protected static string $resource = CountryResource::class;

    protected function afterCreate(): void
    {
        /** @var Country $record */
        $record = $this->record;

        $this->logAdminAction('country.created', $record, [
            'iso2' => $record->iso2,
            'name' => $record->name,
            'phone_code' => $record->phone_code,
        ]);
    }
}
