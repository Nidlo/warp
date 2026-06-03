<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AuditLog;
use Filament\Commands\MakeUserCommand as BaseMakeUserCommand;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

/**
 * AD-NIDLO-ADMIN-15 / QA-AD-PERM-006 - Override Filament's make:filament-user
 * to (a) split "Name" into first_name + last_name (our schema), and (b) prompt
 * for a role assignment after user creation, audit-logged. Without (b) the
 * created admin has no permissions and panel access is denied - the role
 * prompt closes that footgun.
 */
class MakeFilamentUserCommand extends BaseMakeUserCommand
{
    /**
     * @return array{'first_name': string, 'last_name': string, 'email': string, 'password': string}
     */
    protected function getUserData(): array
    {
        $name = $this->options['name'] ?? text(
            label: 'Full name',
            placeholder: 'Ada Lovelace',
            required: true,
        );

        $parts = preg_split('/\s+/', trim((string) $name), 2);
        $firstName = $parts[0] ?? $name;
        $lastName = $parts[1] ?? '';

        return [
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $this->options['email'] ?? text(
                label: 'Email address',
                required: true,
                validate: fn (string $email): ?string => match (true) {
                    ! filter_var($email, FILTER_VALIDATE_EMAIL) => 'The email address must be valid.',
                    static::getUserModel()::where('email', $email)->exists() => 'A user with this email address already exists.',
                    default => null,
                },
            ),
            'password' => Hash::make($this->options['password'] ?? password(
                label: 'Password',
                required: true,
            )),
        ];
    }

    protected function createUser(): Authenticatable
    {
        /** @var \App\Models\User $user */
        $user = parent::createUser();

        $roleName = select(
            label: 'Assign which role?',
            options: $this->availableRoleOptions(),
            required: true,
        );

        $user->assignRole($roleName);

        AuditLog::create([
            // audit_logs.actor_id is NOT NULL - console invocations have no
            // session actor, so we self-attest with the newly-created user's
            // own id and flag via_console=true in metadata.
            'actor_id' => $user->getKey(),
            'action' => 'admin_user.created_via_console',
            'subject_type' => $user->getMorphClass(),
            'subject_id' => $user->getKey(),
            'metadata' => [
                'email' => $user->email,
                'role' => $roleName,
                'via_console' => true,
            ],
            'ip' => null,
            'user_agent' => 'artisan:make:filament-user',
        ]);

        return $user;
    }

    /**
     * @return array<string, string>
     */
    private function availableRoleOptions(): array
    {
        $roles = Role::query()->pluck('name')->all();

        if ($roles === []) {
            // Fallback: AdminRoleSeeder hasn't run yet - let the operator pick
            // any role name; assignRole will error if it doesn't exist.
            $roles = ['super-admin', 'finance', 'support', 'moderator'];
        }

        return array_combine($roles, $roles);
    }
}
