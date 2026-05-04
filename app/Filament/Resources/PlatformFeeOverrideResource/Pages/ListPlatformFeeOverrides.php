<?php

declare(strict_types=1);

namespace App\Filament\Resources\PlatformFeeOverrideResource\Pages;

use App\Filament\Resources\PlatformFeeOverrideResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPlatformFeeOverrides extends ListRecords
{
    protected static string $resource = PlatformFeeOverrideResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
