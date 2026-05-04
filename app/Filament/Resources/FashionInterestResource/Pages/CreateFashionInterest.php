<?php

declare(strict_types=1);

namespace App\Filament\Resources\FashionInterestResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\FashionInterestResource;
use App\Models\FashionInterest;
use Filament\Resources\Pages\CreateRecord;

class CreateFashionInterest extends CreateRecord
{
    use LogsAdminActions;

    protected static string $resource = FashionInterestResource::class;

    protected function afterCreate(): void
    {
        /** @var FashionInterest $record */
        $record = $this->record;

        $this->logAdminAction('fashion_interest.created', $record, [
            'name' => $record->name,
            'slug' => $record->slug,
            'category' => $record->category,
        ]);
    }
}
