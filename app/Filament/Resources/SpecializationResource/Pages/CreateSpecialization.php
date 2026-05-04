<?php

declare(strict_types=1);

namespace App\Filament\Resources\SpecializationResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\SpecializationResource;
use App\Models\Specialization;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Str;

class CreateSpecialization extends CreateRecord
{
    use LogsAdminActions;

    protected static string $resource = SpecializationResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (empty($data['slug']) && ! empty($data['name'])) {
            $data['slug'] = Str::slug((string) $data['name']);
        }

        return $data;
    }

    protected function afterCreate(): void
    {
        /** @var Specialization $record */
        $record = $this->record;

        $this->logAdminAction('specialization.created', $record, [
            'name' => $record->name,
            'slug' => $record->slug,
        ]);
    }
}
