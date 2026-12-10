<?php

declare(strict_types=1);

use App\Filament\Resources\AuditLogResource\Pages\ListAuditLogs;
use App\Models\AuditLog;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Permission::firstOrCreate(['name' => 'audit_log.view', 'guard_name' => 'web']);
    $superAdmin = Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    $superAdmin->syncPermissions(['audit_log.view']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    foreach (['user.suspended', 'order.refunded', 'payment.retried'] as $i => $action) {
        $log = AuditLog::create([
            'actor_id' => $this->admin->id,
            'action' => $action,
            'subject_type' => null,
            'subject_id' => null,
            'metadata' => ['note' => "row #{$i}"],
            'ip' => '127.0.0.1',
            'user_agent' => 'Pest',
        ]);
        $log->forceFill(['created_at' => now()->subDays(2 - $i)])->save();
    }

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

/**
 * Direct invocation of the protected doExport() method so we can capture the
 * streamed body. Filament's callAction() returns the Livewire test object,
 * not the response, so we can't read the stream through that path.
 *
 * @param  array{from: string, until: string, format: string}  $filters
 */
function captureExportBody(User $admin, array $filters): string
{
    test()->actingAs($admin);
    $page = new ListAuditLogs;

    $reflection = new ReflectionMethod($page, 'doExport');
    $reflection->setAccessible(true);
    $response = $reflection->invoke($page, $filters);

    ob_start();
    $response->sendContent();

    return (string) ob_get_clean();
}

it('streams a CSV export with header row and all rows in the date range', function (): void {
    $body = captureExportBody($this->admin, [
        'from' => now()->subDays(3)->toDateString(),
        'until' => now()->toDateString(),
        'format' => 'csv',
    ]);

    expect($body)->toContain('id,created_at,actor_id,action');
    expect($body)->toContain('user.suspended');
    expect($body)->toContain('order.refunded');
    expect($body)->toContain('payment.retried');
});

it('streams a JSONL export with one record per line', function (): void {
    $body = captureExportBody($this->admin, [
        'from' => now()->subDays(3)->toDateString(),
        'until' => now()->toDateString(),
        'format' => 'jsonl',
    ]);

    $lines = array_values(array_filter(explode("\n", $body)));
    // 3 seeded rows + the audit_log.exported entry that doExport() writes
    // before streaming, so the export includes itself (intentional - keeps
    // the audit trail self-consistent for any downstream B2 backup).
    expect($lines)->toHaveCount(4);

    foreach ($lines as $line) {
        $row = json_decode($line, true);
        expect($row)->toBeArray();
        expect($row)->toHaveKeys(['id', 'created_at', 'actor_id', 'action', 'metadata']);
    }

    $actions = array_map(fn (string $line) => json_decode($line, true)['action'], $lines);
    expect($actions)->toContain('audit_log.exported');
});

it('respects the date filter (excludes rows outside the range)', function (): void {
    $body = captureExportBody($this->admin, [
        'from' => now()->addDays(5)->toDateString(),
        'until' => now()->addDays(6)->toDateString(),
        'format' => 'csv',
    ]);

    expect(trim($body))->toBe('id,created_at,actor_id,action,subject_type,subject_id,ip,user_agent,metadata');
});

it('writes an audit_log.exported entry with row count + format metadata', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(ListAuditLogs::class)
        ->callAction('export_audit_log', data: [
            'from' => now()->subDays(3)->toDateString(),
            'until' => now()->toDateString(),
            'format' => 'csv',
        ]);

    $exportLog = AuditLog::query()->where('action', 'audit_log.exported')->first();
    expect($exportLog)->not->toBeNull();
    expect($exportLog->actor_id)->toBe($this->admin->id);
    expect($exportLog->metadata['format'])->toBe('csv');
    expect($exportLog->metadata['row_count'])->toBe(3);
    expect($exportLog->metadata)->toHaveKeys(['from', 'until', 'format', 'row_count']);
});
