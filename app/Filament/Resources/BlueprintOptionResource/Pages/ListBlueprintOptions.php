<?php

declare(strict_types=1);

namespace App\Filament\Resources\BlueprintOptionResource\Pages;

use App\Filament\Resources\BlueprintOptionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListBlueprintOptions extends ListRecords
{
    protected static string $resource = BlueprintOptionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
