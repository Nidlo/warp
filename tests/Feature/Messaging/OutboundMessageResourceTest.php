<?php

declare(strict_types=1);

use App\Enums\MessageChannel;
use App\Enums\MessageStatus;
use App\Filament\Resources\OutboundMessageResource;
use App\Filament\Resources\OutboundMessageResource\Pages\ListOutboundMessages;
use App\Models\AuditLog;
use App\Models\OutboundMessage;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    Permission::firstOrCreate(['name' => 'messaging.view', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'messaging.retry', 'guard_name' => 'web']);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('grants the message log to a user with messaging.view and denies others', function (): void {
    $viewer = User::factory()->create();
    $viewer->givePermissionTo('messaging.view');
    $this->actingAs($viewer);
    expect(OutboundMessageResource::canViewAny())->toBeTrue();

    $stranger = User::factory()->create();
    $this->actingAs($stranger);
    expect(OutboundMessageResource::canViewAny())->toBeFalse();
});

it('retries a failed message from the admin page and audit-logs it', function (): void {
    Http::fake(['sms.arkesel.com/*' => Http::response(['data' => [['id' => 'ark-ok']]], 200)]);

    $admin = User::factory()->create();
    $admin->givePermissionTo(['messaging.view', 'messaging.retry']);
    $this->actingAs($admin);

    $message = OutboundMessage::create([
        'channel' => MessageChannel::Sms,
        'category' => 'general',
        'provider' => 'arkesel',
        'recipient' => '+233241234567',
        'body' => 'hello again',
        'status' => MessageStatus::Failed,
    ]);

    $page = new ListOutboundMessages;
    $page->retryRecord($message);

    $message->refresh();
    expect($message->status)->toBe(MessageStatus::Sent);
    expect($message->attempts)->toBe(2);

    expect(AuditLog::query()->where('action', 'messaging.retried')->exists())->toBeTrue();
});

it('shows icon row actions and still hides retry for one-time codes', function (): void {
    $admin = User::factory()->create();
    $admin->givePermissionTo(['messaging.view', 'messaging.retry']);
    $this->actingAs($admin);

    $failed = OutboundMessage::create([
        'channel' => MessageChannel::Sms,
        'category' => 'general',
        'provider' => 'arkesel',
        'recipient' => '+233241234567',
        'body' => 'hello',
        'status' => MessageStatus::Failed,
    ]);
    $otp = OutboundMessage::create([
        'channel' => MessageChannel::Sms,
        'category' => 'otp',
        'provider' => 'arkesel',
        'recipient' => '+233241234568',
        'body' => '[one-time code withheld from the log]',
        'status' => MessageStatus::Failed,
    ]);

    Livewire\Livewire::test(ListOutboundMessages::class)
        ->assertTableActionVisible('retry', $failed)
        ->assertTableActionHidden('retry', $otp)
        ->assertSeeHtml('fi-icon-btn');
});
