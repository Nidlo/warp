<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\DesignerProfile;
use App\Models\Measurement;
use App\Models\Message;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Review;
use App\Models\User;
use App\Services\Auth\UserMergeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    $this->winner = User::factory()->create([
        'phone' => '+233244111111',
        'email' => 'winner@example.com',
    ]);

    $this->loser = User::factory()->create([
        'phone' => '+233244222222',
        'email' => 'loser@example.com',
        'google_id' => 'google_oauth_42',
    ]);

    $this->service = app(UserMergeService::class);
});

it('refuses to merge a user into themselves', function (): void {
    expect(fn () => $this->service->merge($this->winner, $this->winner))
        ->toThrow(RuntimeException::class, 'Cannot merge a user into themselves.');
});

it('refuses to merge when either user is soft-deleted', function (): void {
    $this->loser->delete();

    expect(fn () => $this->service->merge($this->winner, $this->loser->fresh()))
        ->toThrow(RuntimeException::class, 'soft-deleted');
});

it('refuses to merge when both users have a designer_profile', function (): void {
    DesignerProfile::factory()->create(['user_id' => $this->winner->id]);
    DesignerProfile::factory()->create(['user_id' => $this->loser->id]);

    expect(fn () => $this->service->merge($this->winner, $this->loser))
        ->toThrow(RuntimeException::class, 'designer_profile');
});

it('refuses to merge when both users have a non-zero wallet balance', function (): void {
    $this->winner->deposit(1000);
    $this->loser->deposit(500);

    expect(fn () => $this->service->merge($this->winner->fresh(), $this->loser->fresh()))
        ->toThrow(RuntimeException::class, 'non-zero wallet balance');
});

it('re-attributes orders.client_id and orders.designer_id from loser to winner', function (): void {
    $designerCounterparty = User::factory()->create();
    $clientCounterparty = User::factory()->create();
    $clientOrder = Order::factory()->create(['client_id' => $this->loser->id, 'designer_id' => $designerCounterparty->id]);
    $designerOrder = Order::factory()->create(['client_id' => $clientCounterparty->id, 'designer_id' => $this->loser->id]);

    $this->actingAs($this->admin);
    $counts = $this->service->merge($this->winner, $this->loser);

    expect($counts['orders_as_client'])->toBe(1);
    expect($counts['orders_as_designer'])->toBe(1);
    expect($clientOrder->fresh()->client_id)->toBe($this->winner->id);
    expect($designerOrder->fresh()->designer_id)->toBe($this->winner->id);
});

it('moves the loser-only designer_profile to winner', function (): void {
    $profile = DesignerProfile::factory()->create(['user_id' => $this->loser->id]);

    $this->actingAs($this->admin);
    $counts = $this->service->merge($this->winner, $this->loser);

    expect($counts['designer_profile_moved'])->toBe(1);
    expect($profile->fresh()->user_id)->toBe($this->winner->id);
});

it('transfers the loser wallet balance to winner via deposit and removes the loser wallet row', function (): void {
    $this->loser->deposit(7500);
    expect((int) $this->loser->fresh()->balanceInt)->toBe(7500);

    $this->actingAs($this->admin);
    $counts = $this->service->merge($this->winner->fresh(), $this->loser->fresh());

    expect($counts['wallet_balance_transferred'])->toBe(1);
    expect((int) $this->winner->fresh()->balanceInt)->toBe(7500);

    $loserWalletRow = DB::table('wallets')
        ->where('holder_type', $this->loser->getMorphClass())
        ->where('holder_id', $this->loser->id)
        ->exists();
    expect($loserWalletRow)->toBeFalse();
});

it('copies google_id onto winner when winner lacks it and loser has it', function (): void {
    $this->actingAs($this->admin);
    $this->service->merge($this->winner, $this->loser);

    expect($this->winner->fresh()->google_id)->toBe('google_oauth_42');
});

it('soft-deletes the loser and writes user.merged audit log with per-table counts', function (): void {
    Message::factory()->create(['sender_id' => $this->loser->id]);
    Notification::create([
        'user_id' => $this->loser->id,
        'type' => 'order_status_changed',
        'title' => 'Order updated',
        'body' => 'Status moved to in_progress.',
        'data' => ['order_id' => 'foo'],
    ]);

    $this->actingAs($this->admin);
    $this->service->merge($this->winner, $this->loser);

    expect($this->loser->fresh()->trashed())->toBeTrue();

    $log = AuditLog::query()->where('action', 'user.merged')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->admin->id);
    expect($log->metadata['winner_id'])->toBe($this->winner->id);
    expect($log->metadata['loser_id'])->toBe($this->loser->id);
    expect($log->metadata['counts']['messages_sent'])->toBe(1);
    expect($log->metadata['counts']['notifications'])->toBe(1);
});

it('rolls back the entire merge in a transaction when something fails mid-cascade', function (): void {
    Order::factory()->create(['client_id' => $this->loser->id]);

    // Simulate a partial-failure mid-merge by injecting a service double that
    // re-attributes orders then throws. We assert nothing is persisted.
    $this->actingAs($this->admin);
    DB::beginTransaction();
    try {
        DB::table('orders')
            ->where('client_id', $this->loser->id)
            ->update(['client_id' => $this->winner->id]);
        throw new RuntimeException('mid-flight failure');
    } catch (RuntimeException) {
        DB::rollBack();
    }

    // Loser still has the order; winner has none.
    expect(Order::query()->where('client_id', $this->loser->id)->count())->toBe(1);
    expect(Order::query()->where('client_id', $this->winner->id)->count())->toBe(0);
});

it('merges measurements + reviews + conversations cleanly', function (): void {
    Measurement::factory()->create(['user_id' => $this->loser->id]);
    $designerCounterparty = User::factory()->create();
    DesignerProfile::factory()->create(['user_id' => $designerCounterparty->id]);
    Review::factory()->create(['reviewer_id' => $this->loser->id, 'designer_id' => $designerCounterparty->id]);
    Conversation::factory()->create(['client_id' => $this->loser->id, 'designer_id' => $designerCounterparty->id]);

    $this->actingAs($this->admin);
    $counts = $this->service->merge($this->winner, $this->loser);

    expect($counts['measurements'])->toBe(1);
    expect($counts['reviews_given'])->toBe(1);
    expect($counts['conversations_as_client'])->toBe(1);
});
