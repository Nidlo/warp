<?php

declare(strict_types=1);

namespace App\Filament\Resources\FashionInterestResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\FashionInterestResource;
use App\Models\FashionInterest;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditFashionInterest extends EditRecord
{
    use LogsAdminActions;

    protected static string $resource = FashionInterestResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->after(function (): void {
                /** @var FashionInterest $record */
                $record = $this->record;
                $this->logAdminAction('fashion_interest.deleted', $record, [
                    'name' => $record->name,
                    'slug' => $record->slug,
                ]);
            }),
        ];
    }

    protected function afterSave(): void
    {
        /** @var FashionInterest $record */
        $record = $this->record;
        $changes = $record->getChanges();

        $this->logAdminAction('fashion_interest.updated', $record, [
            'name' => $record->name,
            'changed' => array_keys($changes),
        ]);
    }
}
