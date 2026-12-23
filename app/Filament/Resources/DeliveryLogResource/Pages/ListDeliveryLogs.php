<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryLogResource\Pages;

use App\Filament\Resources\DeliveryLogResource;
use Filament\Resources\Pages\ListRecords;

class ListDeliveryLogs extends ListRecords
{
    protected static string $resource = DeliveryLogResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
