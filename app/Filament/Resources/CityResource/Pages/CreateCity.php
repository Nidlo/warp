<?php

declare(strict_types=1);

namespace App\Filament\Resources\CityResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\CityResource;
use App\Models\City;
use Filament\Resources\Pages\CreateRecord;

class CreateCity extends CreateRecord
{
    use LogsAdminActions;

    protected static string $resource = CityResource::class;

    protected function afterCreate(): void
    {
        /** @var City $record */
        $record = $this->record;

        $this->logAdminAction('city.created', $record, [
            'name' => $record->name,
            'country_code' => $record->country_code,
        ]);
    }
}
