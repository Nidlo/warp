<?php

declare(strict_types=1);

namespace App\Filament\Resources\RoleResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\RoleResource;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * Spatie Role uses a bigint PK; audit_logs.subject_id is UUID-typed. Every
 * logAdminAction call here passes null subject + puts the role identifier
 * in metadata so the morph-target type-mismatch doesn't blow up the insert.
 */
class EditRole extends EditRecord
{
    use LogsAdminActions;

    protected static string $resource = RoleResource::class;

    /** @var array<string, mixed> */
    private array $originalSnapshot = [];

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->before(function (DeleteAction $action): void {
                    /** @var Role $record */
                    $record = $this->record;

                    if ($record->name === 'super-admin') {
                        $this->logAdminAction('role.delete_blocked_super_admin', null, [
                            'role_id' => $record->getKey(),
                            'name' => $record->name,
                        ]);

                        FilamentNotification::make()
                            ->title('Cannot delete the super-admin role')
                            ->body('Deleting it would brick admin access. Block is by design.')
                            ->danger()
                            ->send();

                        $action->cancel();
                        $action->halt();
                    }
                })
                ->after(function (): void {
                    /** @var Role $record */
                    $record = $this->record;

                    $this->logAdminAction('role.deleted', null, [
                        'role_id' => $record->getKey(),
                        'name' => $record->name,
                    ]);
                }),
        ];
    }

    protected function beforeSave(): void
    {
        /** @var Role $record */
        $record = $this->record;

        $this->originalSnapshot = [
            'name' => $record->name,
            'permissions' => $record->permissions()->pluck('name')->sort()->values()->all(),
        ];

        if ($record->name === 'super-admin' && ($this->data['name'] ?? null) !== 'super-admin') {
            $this->logAdminAction('role.rename_blocked_super_admin', null, [
                'role_id' => $record->getKey(),
                'attempted' => $this->data['name'] ?? null,
            ]);

            FilamentNotification::make()
                ->title('Cannot rename the super-admin role')
                ->body('The Gate::before pass keys on the literal name "super-admin". Renaming would brick blanket access.')
                ->danger()
                ->send();

            // Halt the save by throwing a validation exception on the name field.
            throw ValidationException::withMessages([
                'data.name' => 'The super-admin role name is locked.',
            ]);
        }
    }

    protected function afterSave(): void
    {
        /** @var Role $record */
        $record = $this->record;

        $newPermissions = $record->permissions()->pluck('name')->sort()->values()->all();
        $previous = $this->originalSnapshot['permissions'] ?? [];

        $changes = $record->getChanges();
        $permissionChanges = $newPermissions !== $previous;

        if ($permissionChanges) {
            $this->logAdminAction('role.permissions_updated', null, [
                'role_id' => $record->getKey(),
                'name' => $record->name,
                'previous' => $previous,
                'new' => $newPermissions,
                'added' => array_values(array_diff($newPermissions, $previous)),
                'removed' => array_values(array_diff($previous, $newPermissions)),
            ]);
        }

        if (! empty($changes)) {
            $this->logAdminAction('role.updated', null, [
                'role_id' => $record->getKey(),
                'name' => $record->name,
                'changed' => array_keys($changes),
            ]);
        }
    }
}
