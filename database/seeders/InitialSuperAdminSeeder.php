<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

/**
 * QA-AD-PHASE0-005 — Seeds the bootstrap super-admin account on a fresh
 * deployment. Reads INITIAL_ADMIN_EMAIL + INITIAL_ADMIN_PASSWORD from env.
 * Idempotent — running twice is a no-op (firstOrCreate by email + skip if
 * any super-admin already exists). Audit-logged so the trail starts at the
 * bootstrap event.
 *
 * Defaults are dev-only; real deployments MUST set the env vars before
 * running `db:seed`. The default password literally says "change-me-now"
 * to nudge ops to rotate immediately.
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

        // If any super-admin user already exists, skip silently — the bootstrap
        // event has already happened.
        $alreadyExists = User::query()
            ->whereHas('roles', fn ($q) => $q->where('name', 'super-admin'))
            ->exists();

        if ($alreadyExists) {
            $this->command?->info('InitialSuperAdminSeeder: a super-admin user already exists; skipping.');

            return;
        }

        $email = (string) env('INITIAL_ADMIN_EMAIL', 'snad@nidlo.test');
        $password = (string) env('INITIAL_ADMIN_PASSWORD', 'change-me-now');

        $user = User::query()->firstOrCreate(
            ['email' => $email],
            [
                'first_name' => 'Snad',
                'last_name' => '',
                'password' => Hash::make($password),
                'country_code' => 'GH',
                'is_verified' => true,
                'email_verified_at' => now(),
            ]
        );

        $user->assignRole($superAdminRole);

        AuditLog::create([
            // Bootstrap event — the seeded user is its own actor (audit_logs.actor_id is NOT NULL).
            'actor_id' => $user->getKey(),
            'action' => 'admin_user.seeded_initial',
            'subject_type' => $user->getMorphClass(),
            'subject_id' => $user->getKey(),
            'metadata' => [
                'email' => $email,
                'role' => 'super-admin',
                'via_seeder' => true,
            ],
            'ip' => null,
            'user_agent' => 'seeder:InitialSuperAdminSeeder',
        ]);

        $this->command?->info("InitialSuperAdminSeeder: created super-admin {$email}.");
    }
}
