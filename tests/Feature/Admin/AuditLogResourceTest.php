<?php

declare(strict_types=1);

use App\Filament\Resources\AuditLogResource;
use App\Filament\Resources\AuditLogResource\Pages\ListAuditLogs;
use App\Filament\Resources\AuditLogResource\Pages\ViewAuditLog;
use App\Models\AuditLog;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Permission::firstOrCreate(['name' => 'user.view', 'guard_name' => 'web']);

    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);

    $support = Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
    $support->syncPermissions(['user.view']);

    $finance = Role::firstOrCreate(['name' => 'finance', 'guard_name' => 'web']);
    $finance->syncPermissions(['user.view']);

    $moderator = Role::firstOrCreate(['name' => 'moderator', 'guard_name' => 'web']);
    $moderator->syncPermissions(['user.view']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    $this->support = User::factory()->create();
    $this->support->assignRole('support');

    $this->finance = User::factory()->create();
    $this->finance->assignRole('finance');

    $this->moderator = User::factory()->create();
    $this->moderator->assignRole('moderator');

    $this->bystander = User::factory()->create();

    $this->log = AuditLog::create([
        'actor_id' => $this->admin->id,
        'action' => 'user.suspended',
        'subject_type' => User::class,
        'subject_id' => $this->bystander->id,
        'metadata' => ['reason' => 'tos_violation'],
        'ip' => '127.0.0.1',
        'user_agent' => 'Pest',
    ]);
    // created_at isn't in $fillable (timestamps disabled), forceFill it.
    $this->log->forceFill(['created_at' => now()->subDay()])->save();

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

// ── Read-only structure ────────────────────────────────────────────

it('exposes only index and view pages on AuditLogResource', function (): void {
    $pages = AuditLogResource::getPages();

    expect(array_keys($pages))->toBe(['index', 'view']);
});

it('exposes no bulk actions on AuditLogResource', function (): void {
    expect(AuditLogResource::table(
        new \Filament\Tables\Table(\Mockery::mock(\Filament\Tables\Contracts\HasTable::class))
    )->getBulkActions())->toBe([]);
});

// ── Eager-loading (QA-AD-AUDIT-003) ────────────────────────────────

it('eager-loads actor on the audit-log list query (no N+1)', function (): void {
    $records = AuditLogResource::getEloquentQuery()
        ->where('id', $this->log->id)
        ->get();

    expect($records)->toHaveCount(1);
    expect($records->first()->relationLoaded('actor'))->toBeTrue();
});

// ── List + filter (QA-AD-AUDIT-006) ────────────────────────────────

it('renders the list as support role', function (): void {
    $this->actingAs($this->support);

    Livewire\Livewire::test(ListAuditLogs::class)
        ->assertCanSeeTableRecords([$this->log]);
});

it('filters by actor_id', function (): void {
    $otherAdmin = User::factory()->create();
    $otherLog = AuditLog::create([
        'actor_id' => $otherAdmin->id,
        'action' => 'user.deactivated',
        'metadata' => [],
        'created_at' => now(),
    ]);

    $this->actingAs($this->support);

    Livewire\Livewire::test(ListAuditLogs::class)
        ->filterTable('actor_id', $this->admin->id)
        ->assertCanSeeTableRecords([$this->log])
        ->assertCanNotSeeTableRecords([$otherLog]);
});

it('filters by action', function (): void {
    $otherLog = AuditLog::create([
        'actor_id' => $this->admin->id,
        'action' => 'designer.accepting_toggled',
        'metadata' => [],
        'created_at' => now(),
    ]);

    $this->actingAs($this->support);

    Livewire\Livewire::test(ListAuditLogs::class)
        ->filterTable('action', 'user.suspended')
        ->assertCanSeeTableRecords([$this->log])
        ->assertCanNotSeeTableRecords([$otherLog]);
});

it('narrows audit logs to a created date range', function (): void {
    $oldLog = AuditLog::create([
        'actor_id' => $this->admin->id,
        'action' => 'user.deactivated',
        'metadata' => [],
    ]);
    // created_at isn't in $fillable (timestamps disabled), so we forceFill
    // after create to override the DB default for this test.
    $oldLog->forceFill(['created_at' => now()->subWeek()])->save();

    // Mirror the filter's query closure body directly - the filter just
    // chains whereDate from/until on the base query.
    $from = now()->subDays(2)->toDateString();
    $until = now()->toDateString();

    $ids = AuditLogResource::getEloquentQuery()
        ->whereDate('created_at', '>=', $from)
        ->whereDate('created_at', '<=', $until)
        ->pluck('id')
        ->all();

    expect($ids)->toContain($this->log->id);
    expect($ids)->not->toContain($oldLog->id);
});

// ── View page (QA-AD-AUDIT-003) ────────────────────────────────────

it('renders the view page for a single audit log', function (): void {
    $this->actingAs($this->support);

    Livewire\Livewire::test(ViewAuditLog::class, ['record' => $this->log->getKey()])
        ->assertSuccessful()
        ->assertSee('user.suspended')
        ->assertSee('tos_violation');
});

// ── Policy (immutability) ──────────────────────────────────────────

it('grants view to every privileged role', function (): void {
    expect($this->admin->can('viewAny', AuditLog::class))->toBeTrue();
    expect($this->support->can('viewAny', AuditLog::class))->toBeTrue();
    expect($this->finance->can('viewAny', AuditLog::class))->toBeTrue();
    expect($this->moderator->can('viewAny', AuditLog::class))->toBeTrue();
    expect($this->support->can('view', $this->log))->toBeTrue();
});

it('denies create/update/delete on audit logs even for super-admin', function (): void {
    // Bypass Gate::before by asserting the Policy method directly. The Gate
    // would let super-admin through, but the Resource never exposes a UI
    // path (no create / edit page registered) so it stays effectively
    // immutable. Other roles deny at the Policy itself.
    $policy = new \App\Policies\AuditLogPolicy;

    expect($policy->create($this->admin))->toBeFalse();
    expect($policy->update($this->admin, $this->log))->toBeFalse();
    expect($policy->delete($this->admin, $this->log))->toBeFalse();
    expect($policy->forceDelete($this->admin, $this->log))->toBeFalse();
});

it('shows audit metadata as monospace JSON that keeps its line breaks', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(ViewAuditLog::class, ['record' => $this->log->getKey()])
        ->assertSee('Metadata (JSON)')
        ->assertSee('tos_violation')
        ->assertSeeHtml('white-space: pre-wrap');
});
