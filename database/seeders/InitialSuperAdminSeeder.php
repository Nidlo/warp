<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Spatie\Permission\Models\Role;

/**
 * QA-AD-PHASE0-005 - Seeds the bootstrap super-admin account on a fresh
 * deployment, and stays safe + idempotent for every re-seed thereafter.
 *
 * Contract:
 *   - Reads admin.bootstrap.email / .password / .reset_password via config(),
 *     NEVER env() directly. See config/admin.php for why (config:cache makes
 *     env() return null after the first cache).
 *   - Idempotent PER CONFIGURED EMAIL, not per "any super-admin". Re-running
 *     with the same email is a no-op. Re-running with a NEW email promotes
 *     that user without demoting whoever else already holds the role.
 *   - Never deletes, never demotes. Multiple super-admins is fine. Drift in
 *     the user record (first name, country) is left alone; the seeder only
 *     guarantees the email exists, the role is attached, and (opt-in) the
 *     password matches the configured value.
 *   - Password is written on first create. On subsequent runs it is only
 *     rotated when `admin.bootstrap.reset_password` is explicitly true,
 *     so re-seeding doesn't silently invalidate an admin's working password.
 *   - Refuses to run in production when the email is empty (defaults are
 *     dev-only; production must set INITIAL_ADMIN_EMAIL explicitly).
 */
class InitialSuperAdminSeeder extends Seeder
{
    public function run(): void
    {
        $superAdminRole = Role::query()->where('name', 'super-admin')->first();

        if ($superAdminRole === null) {
            $this->command?->warn('Skipping InitialSuperAdminSeeder: super-admin role does not exist. Run AdminRoleSeeder first.');

            return;
        }

        $email = config('admin.bootstrap.email');
        $password = config('admin.bootstrap.password');
        $resetPassword = (bool) config('admin.bootstrap.reset_password', false);

        if (! is_string($email) || $email === '') {
            if (app()->environment('production')) {
                throw new RuntimeException(
                    'InitialSuperAdminSeeder: INITIAL_ADMIN_EMAIL is required in production. '.
                    'Set it in .env, run `make recache`, then re-run the seeder.'
                );
            }

            // Dev / local / testing fallback. Real deployments must set these.
            $email = 'snad@nidlo.test';
        }

        if (! is_string($password) || $password === '') {
            if (app()->environment('production')) {
                throw new RuntimeException(
                    'InitialSuperAdminSeeder: INITIAL_ADMIN_PASSWORD is required in production. '.
                    'Set it in .env, run `make recache`, then re-run the seeder.'
                );
            }

            $password = 'change-me-now';
        }

        $existing = User::query()->where('email', $email)->first();

        if ($existing === null) {
            $user = User::query()->create([
                'email' => $email,
                'first_name' => 'Snad',
                'last_name' => '',
                'password' => Hash::make($password),
                'country_code' => 'GH',
                'is_verified' => true,
                'email_verified_at' => now(),
            ]);

            $user->assignRole($superAdminRole);
            $this->auditBootstrap($user, 'admin_user.seeded_initial', ['email' => $email]);

            $this->command?->info("InitialSuperAdminSeeder: created super-admin {$email}.");

            return;
        }

        $user = $existing;
        $changes = [];

        if (! $user->hasRole('super-admin')) {
            $user->assignRole($superAdminRole);
            $changes[] = 'role_attached';
        }

        if ($resetPassword) {
            $user->forceFill(['password' => Hash::make($password)])->save();
            $changes[] = 'password_reset';
        }

        if ($changes === []) {
            $this->command?->info("InitialSuperAdminSeeder: {$email} already configured; no-op.");

            return;
        }

        $this->auditBootstrap($user, 'admin_user.bootstrap_updated', [
            'email' => $email,
            'changes' => $changes,
        ]);

        $this->command?->info("InitialSuperAdminSeeder: updated {$email} (".implode(', ', $changes).').');
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function auditBootstrap(User $user, string $action, array $metadata): void
    {
        AuditLog::create([
            // Bootstrap event - the seeded user is its own actor.
            'actor_id' => $user->getKey(),
            'action' => $action,
            'subject_type' => $user->getMorphClass(),
            'subject_id' => $user->getKey(),
            'metadata' => array_merge(['role' => 'super-admin', 'via_seeder' => true], $metadata),
            'ip' => null,
            'user_agent' => 'seeder:InitialSuperAdminSeeder',
        ]);
    }
}
