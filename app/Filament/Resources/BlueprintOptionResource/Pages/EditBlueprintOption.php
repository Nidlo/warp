<?php

declare(strict_types=1);

namespace App\Filament\Resources\BlueprintOptionResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\BlueprintOptionResource;
use App\Models\BlueprintOption;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditBlueprintOption extends EditRecord
{
    use LogsAdminActions;

    protected static string $resource = BlueprintOptionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function afterSave(): void
    {
        /** @var BlueprintOption $record */
        $record = $this->record;

        $this->logAdminAction('blueprint_option.edited', $record, [
            'category' => $record->category,
            'value' => $record->value,
            'label' => $record->label,
            'is_active' => $record->is_active,
            'is_pending' => $record->is_pending,
        ]);
    }
}
