<?php

declare(strict_types=1);

namespace App\Filament\Resources\FashionInterestResource\Pages;

use App\Filament\Resources\FashionInterestResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListFashionInterests extends ListRecords
{
    protected static string $resource = FashionInterestResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
