<?php

declare(strict_types=1);

namespace App\Filament\Resources\MeasurementResource\Pages;

use App\Filament\Resources\MeasurementResource;
use Filament\Resources\Pages\ListRecords;

class ListMeasurements extends ListRecords
{
    protected static string $resource = MeasurementResource::class;

    // No header CreateAction - measurements are not seeded from the panel.
    // The Body Vault (user-side) and the order-flow walk-in capture are
    // the only legitimate authoring surfaces.
    protected function getHeaderActions(): array
    {
        return [];
    }
}
