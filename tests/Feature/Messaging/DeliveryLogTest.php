<?php

declare(strict_types=1);

use App\Enums\DeliveryStatus;
use App\Filament\Resources\DeliveryLogResource;
use App\Filament\Resources\DeliveryLogResource\Pages\ListDeliveryLogs;
use App\Models\DeliveryLog;
use App\Models\Notification;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

it('moves the status forward only', function (): void {
    $log = DeliveryLog::factory()->create(['status' => DeliveryStatus::Sent]);

    expect($log->advanceTo(DeliveryStatus::Read))->toBeTrue()
        ->and($log->advanceTo(DeliveryStatus::Delivered))->toBeFalse()
        ->and($log->advanceTo(DeliveryStatus::Read))->toBeFalse()
        ->and($log->fresh()->status)->toBe(DeliveryStatus::Read);
});

it('keeps a failed send failed', function (): void {
    $log = DeliveryLog::factory()->create(['status' => DeliveryStatus::Sent]);

    expect($log->advanceTo(DeliveryStatus::Failed, 'bot_blocked'))->toBeTrue()
        ->and($log->advanceTo(DeliveryStatus::Delivered))->toBeFalse()
        ->and($log->fresh())
        ->status->toBe(DeliveryStatus::Failed)
        ->error_code->toBe('bot_blocked');
});

it('logs one row per notification per channel', function (): void {
    $user = User::factory()->create();
    $notification = Notification::factory()->for($user)->create();
    DeliveryLog::factory()->for($user)->create(['notification_id' => $notification->id, 'channel' => 'push']);
    DeliveryLog::factory()->for($user)->create(['notification_id' => $notification->id, 'channel' => 'email']);

    DeliveryLog::factory()->for($user)->create(['notification_id' => $notification->id, 'channel' => 'push']);
})->throws(QueryException::class);

it('has no column that could hold the text or the recipient', function (): void {
    expect(Schema::getColumnListing('delivery_logs'))->toEqualCanonicalizing([
        'id', 'notification_id', 'user_id', 'channel', 'category', 'provider_message_id',
        'status', 'cost_estimate_minor', 'error_code', 'created_at', 'updated_at',
    ]);
});

it('prunes delivery logs past the retention window', function (): void {
    $old = DeliveryLog::factory()->create(['created_at' => now()->subDays(400)]);
    $recent = DeliveryLog::factory()->create();

    $this->artisan('messaging:prune')->assertSuccessful();

    expect(DeliveryLog::query()->whereKey($old->id)->exists())->toBeFalse()
        ->and(DeliveryLog::query()->whereKey($recent->id)->exists())->toBeTrue();
});

it('shows the log read-only to staff who can view messaging', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Permission::firstOrCreate(['name' => 'messaging.view', 'guard_name' => 'web']);
    $viewer = User::factory()->create();
    $viewer->givePermissionTo('messaging.view');
    $logs = DeliveryLog::factory()->count(2)->create();

    $this->actingAs(User::factory()->create());
    expect(DeliveryLogResource::canViewAny())->toBeFalse();

    $this->actingAs($viewer);
    expect(DeliveryLogResource::canViewAny())->toBeTrue()
        ->and(DeliveryLogResource::canCreate())->toBeFalse()
        ->and(DeliveryLogResource::canEdit($logs->first()))->toBeFalse();

    Livewire::test(ListDeliveryLogs::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords($logs)
        ->filterTable('status', 'sent')
        ->assertCanSeeTableRecords($logs);
});
