<?php

declare(strict_types=1);

namespace App\Filament\Resources\BlueprintOptionResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\BlueprintOptionResource;
use App\Models\BlueprintOption;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Str;

class CreateBlueprintOption extends CreateRecord
{
    use LogsAdminActions;

    protected static string $resource = BlueprintOptionResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (empty($data['value']) && ! empty($data['label'])) {
            $data['value'] = Str::slug((string) $data['label'], '_');
        }

        return $data;
    }

    protected function afterCreate(): void
    {
        /** @var BlueprintOption $record */
        $record = $this->record;

        $this->logAdminAction('blueprint_option.created', $record, [
            'category' => $record->category,
            'value' => $record->value,
            'label' => $record->label,
        ]);
    }
}
