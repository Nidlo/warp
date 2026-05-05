<?php

declare(strict_types=1);

use App\Filament\Resources\UserResource\Pages\ViewUser;
use App\Models\AuditLog;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    foreach (['user.view', 'user.deactivate', 'moderation.view', 'moderation.remove_content'] as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    $support = Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
    $support->syncPermissions(['user.view', 'user.deactivate', 'moderation.view', 'moderation.remove_content']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');
    $this->support = User::factory()->create();
    $this->support->assignRole('support');
    $this->target = User::factory()->create();

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('warns the user via WarnUser action and audit-logs user.warned', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(ViewUser::class, ['record' => $this->target->getKey()])
        ->callAction('warn_user', data: [
            'reason' => 'Posted prohibited content in chat.',
        ]);

    expect($this->target->fresh()->warning_count)->toBe(1);

    $log = AuditLog::query()->where('action', 'user.warned')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->admin->id);
});

it('auto-suspends after 3 warnings via the action', function (): void {
    $this->actingAs($this->admin);

    foreach (['First.', 'Second.', 'Third.'] as $i => $reason) {
        Livewire\Livewire::test(ViewUser::class, ['record' => $this->target->getKey()])
            ->callAction('warn_user', data: ['reason' => $reason.' Repeated TOS violation.']);
    }

    $fresh = $this->target->fresh();
    expect($fresh->warning_count)->toBe(3);
    expect($fresh->deactivated_at)->not->toBeNull();

    $autoLog = AuditLog::query()->where('action', 'user.auto_suspended_3_warnings')->first();
    expect($autoLog)->not->toBeNull();
});

it('writes a distinct audit key for moderation-context suspend', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(ViewUser::class, ['record' => $this->target->getKey()])
        ->callAction('suspend_from_moderation', data: [
            'reason' => 'Severe TOS violation flagged in moderation queue.',
        ]);

    expect($this->target->fresh()->deactivated_at)->not->toBeNull();

    $modLog = AuditLog::query()->where('action', 'user.suspended_via_moderation')->first();
    expect($modLog)->not->toBeNull();
});
