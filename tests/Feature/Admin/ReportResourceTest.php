<?php

declare(strict_types=1);

use App\Enums\ReportStatus;
use App\Filament\Resources\ReportResource;
use App\Filament\Resources\ReportResource\Pages\ListReports;
use App\Filament\Resources\ReportResource\Pages\ViewReport;
use App\Models\AuditLog;
use App\Models\Report;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    foreach (['user.view', 'moderation.view', 'moderation.remove_content'] as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    $support = Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
    $support->syncPermissions(['user.view', 'moderation.view', 'moderation.remove_content']);
    $finance = Role::firstOrCreate(['name' => 'finance', 'guard_name' => 'web']);
    $finance->syncPermissions([]);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');
    $this->support = User::factory()->create();
    $this->support->assignRole('support');
    $this->finance = User::factory()->create();
    $this->finance->assignRole('finance');

    $this->reporter = User::factory()->create();
    $this->target = User::factory()->create();

    $this->report = Report::factory()->open()->create([
        'reporter_id' => $this->reporter->id,
        'target_type' => User::class,
        'target_id' => $this->target->id,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('eager-loads reporter on the list query', function (): void {
    $records = ReportResource::getEloquentQuery()->where('id', $this->report->id)->get();

    expect($records->first()->relationLoaded('reporter'))->toBeTrue();
});

it('exposes only index + view pages and no bulk actions', function (): void {
    expect(array_keys(ReportResource::getPages()))->toBe(['index', 'view']);
    expect(ReportResource::table(
        new \Filament\Tables\Table(\Mockery::mock(\Filament\Tables\Contracts\HasTable::class))
    )->getBulkActions())->toBe([]);
});

it('renders the list for support role', function (): void {
    $this->actingAs($this->support);

    Livewire\Livewire::test(ListReports::class)
        ->assertCanSeeTableRecords([$this->report]);
});

it('filters by status', function (): void {
    $resolved = Report::factory()->resolved()->create([
        'reporter_id' => $this->reporter->id,
        'target_type' => User::class,
        'target_id' => $this->target->id,
    ]);

    $this->actingAs($this->support);

    Livewire\Livewire::test(ListReports::class)
        ->filterTable('status', ReportStatus::Open->value)
        ->assertCanSeeTableRecords([$this->report])
        ->assertCanNotSeeTableRecords([$resolved]);
});

it('audit-logs resolve', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(ViewReport::class, ['record' => $this->report->getKey()])
        ->callAction('resolve', data: [
            'notes' => 'Reviewed and warned the user; closing.',
        ]);

    $log = AuditLog::query()->where('action', 'report.resolved')->first();
    expect($log)->not->toBeNull();
});

it('denies report view to finance role (no moderation.view)', function (): void {
    expect($this->finance->can('viewAny', Report::class))->toBeFalse();
    expect($this->support->can('viewAny', Report::class))->toBeTrue();
    expect($this->admin->can('viewAny', Report::class))->toBeTrue();
});

it('colours the report status badge on the view page', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(ViewReport::class, ['record' => $this->report->getKey()])
        ->assertSuccessful()
        ->assertSeeHtml('fi-color-warning');
});
