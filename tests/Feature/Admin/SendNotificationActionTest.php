<?php

declare(strict_types=1);

use App\Enums\NotificationType;
use App\Filament\Resources\UserResource\Pages\ViewUser;
use App\Models\AuditLog;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    foreach (['user.view', 'user.deactivate'] as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    $this->target = User::factory()->create();

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('sends a notification via the admin action and audit-logs admin.notification_sent', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(ViewUser::class, ['record' => $this->target->getKey()])
        ->callAction('send_notification', data: [
            'type' => NotificationType::OrderStatusChanged->value,
            'title' => 'Important update on your order',
            'body' => 'Your order has been escalated to priority handling per support request.',
        ]);

    // In-app feed got the notification
    $feedRow = $this->target->notifications()
        ->where('type', NotificationType::OrderStatusChanged->value)
        ->first();
    expect($feedRow)->not->toBeNull();
    expect($feedRow->title)->toBe('Important update on your order');
    expect($feedRow->data['source'])->toBe('admin_dispatch');

    // Audit log row recorded
    $log = AuditLog::query()->where('action', 'admin.notification_sent')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->admin->id);
    expect($log->metadata['recipient_id'])->toBe($this->target->id);
    expect($log->metadata['type'])->toBe(NotificationType::OrderStatusChanged->value);
});
