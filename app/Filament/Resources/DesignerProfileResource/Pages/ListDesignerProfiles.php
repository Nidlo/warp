<?php

declare(strict_types=1);

namespace App\Filament\Resources\DesignerProfileResource\Pages;

use App\Filament\Resources\DesignerProfileResource;
use Filament\Resources\Pages\ListRecords;

class ListDesignerProfiles extends ListRecords
{
    protected static string $resource = DesignerProfileResource::class;
}
