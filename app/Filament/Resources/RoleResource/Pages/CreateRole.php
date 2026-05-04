<?php

declare(strict_types=1);

namespace App\Filament\Resources\RoleResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\RoleResource;
use Filament\Resources\Pages\CreateRecord;
use Spatie\Permission\Models\Role;

class CreateRole extends CreateRecord
{
    use LogsAdminActions;

    protected static string $resource = RoleResource::class;

    protected function afterCreate(): void
    {
        /** @var Role $record */
        $record = $this->record;

        // Spatie Role uses bigint PK while audit_logs.subject_id is UUID;
        // log with null subject and put the role identifier in metadata.
        $this->logAdminAction('role.created', null, [
            'role_id' => $record->getKey(),
            'name' => $record->name,
            'guard_name' => $record->guard_name,
            'permissions' => $record->permissions()->pluck('name')->all(),
        ]);
    }
}
