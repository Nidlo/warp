<?php

declare(strict_types=1);

namespace App\Filament\Resources\SpecializationResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\SpecializationResource;
use App\Models\Specialization;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditSpecialization extends EditRecord
{
    use LogsAdminActions;

    protected static string $resource = SpecializationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->after(function (): void {
                /** @var Specialization $record */
                $record = $this->record;
                $this->logAdminAction('specialization.deleted', $record, [
                    'name' => $record->name,
                    'slug' => $record->slug,
                ]);
            }),
        ];
    }

    protected function afterSave(): void
    {
        /** @var Specialization $record */
        $record = $this->record;
        $changes = $record->getChanges();

        $this->logAdminAction('specialization.updated', $record, [
            'name' => $record->name,
            'changed' => array_keys($changes),
        ]);
    }
}
