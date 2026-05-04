<?php

declare(strict_types=1);

namespace App\Filament\Resources\UserResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\UserResource;
use App\Models\User;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    use LogsAdminActions;

    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function afterSave(): void
    {
        /** @var User $record */
        $record = $this->record;

        $this->logAdminAction('user.identity_updated', $record, [
            'changed' => array_keys($record->getChanges()),
        ]);
    }
}
