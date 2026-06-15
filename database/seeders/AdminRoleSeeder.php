<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Seeds the four admin roles and their permissions from the ROADMAP_ADMIN.md permission matrix.
 * Run once on a fresh install; safe to re-run (uses firstOrCreate).
 */
class AdminRoleSeeder extends Seeder
{
    /** @var list<string> */
    private const PERMISSIONS = [
        // Verification
        'verification.view',
        'verification.approve',
        'verification.reject',
        // Disputes - view: support+finance+moderator+super-admin; resolve: support+super-admin
        'dispute.view',
        'dispute.resolve',
        // Refunds
        'refund.view',
        'refund.issue',
        // Users
        'user.view',
        'user.deactivate',
        'user.impersonate',
        // Orders
        'order.view',
        'order.override_status',
        // Payments
        'payment.view',
        'payment.reconcile',
        // Payouts
        'payout.view',
        'payout.retry',
        // Moderation
        'moderation.view',
        'moderation.remove_content',
        // Settings / Countries
        'country.toggle_active',
        'settings.view',
        'settings.edit',
        // Messaging (outbound SMS/email log + retry; settings are super-admin only via page gate)
        'messaging.view',
        'messaging.retry',
        'messaging.manage_settings',
    ];

    /** @var array<string, list<string>> */
    private const ROLE_PERMISSIONS = [
        'super-admin' => [], // Gets all permissions via Gate::before in AuthServiceProvider
        'support' => [
            'verification.view',
            'verification.approve',
            'verification.reject',
            'dispute.view',
            'dispute.resolve',
            'user.view',
            'user.deactivate',
            'order.view',
            'payment.view',
            'payout.view',
            'moderation.view',
            'moderation.remove_content',
            'messaging.view',
            'messaging.retry',
        ],
        'finance' => [
            'refund.view',
            'refund.issue',
            'payment.view',
            'payment.reconcile',
            'payout.view',
            'payout.retry',
            'order.view',
        ],
        'moderator' => [
            'moderation.view',
            'moderation.remove_content',
            'user.view',
            'user.deactivate',
        ],
    ];

    public function run(): void
    {
        // Reset permission cache to avoid stale guard bindings
        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        foreach (self::PERMISSIONS as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        foreach (self::ROLE_PERMISSIONS as $roleName => $perms) {
            $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);

            if ($roleName !== 'super-admin') {
                $role->syncPermissions($perms);
            }
        }

        $this->command->info('Admin roles and permissions seeded.');
    }
}
