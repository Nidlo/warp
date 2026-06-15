<?php

declare(strict_types=1);

namespace App\Filament\Resources\OutboundMessageResource\Pages;

use App\Filament\Resources\OutboundMessageResource;
use Filament\Resources\Pages\ViewRecord;

class ViewOutboundMessage extends ViewRecord
{
    protected static string $resource = OutboundMessageResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
