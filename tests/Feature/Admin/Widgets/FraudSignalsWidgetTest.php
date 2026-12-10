<?php

declare(strict_types=1);

use App\Enums\PaymentStatus;
use App\Filament\Widgets\FraudSignalsWidget;
use App\Models\Payment;
use App\Models\User;
use App\Models\WalletAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('ranks high-risk users above low-risk ones', function (): void {
    $highRisk = User::factory()->client()->create();
    $lowRisk = User::factory()->client()->create();

    // High-risk: 3 failed payments + 2 wallet accounts in 7d
    Payment::factory()->failed()->count(3)->create([
        'payer_id' => $highRisk->id,
    ]);
    WalletAccount::query()->create([
        'user_id' => $highRisk->id,
        'type' => 'momo',
        'account_number' => '+233200000001',
        'account_name' => 'High Risk',
        'network' => 'mtn',
    ]);
    WalletAccount::query()->create([
        'user_id' => $highRisk->id,
        'type' => 'momo',
        'account_number' => '+233200000002',
        'account_name' => 'High Risk Two',
        'network' => 'mtn',
    ]);

    // Low-risk: 1 successful payment, no wallets in window
    Payment::factory()->success()->create(['payer_id' => $lowRisk->id]);

    $widget = new FraudSignalsWidget;
    $rows = $widget->getRows();

    expect($rows)->not->toBeEmpty();
    expect($rows[0]['user_id'])->toBe($highRisk->id);
    // Low-risk shouldn't be in the list at all (score 0 - filtered)
    expect(collect($rows)->pluck('user_id')->all())->not->toContain($lowRisk->id);

    // Score includes 3 failed (3) + 2 wallets * 3 (6) = at least 9
    expect($rows[0]['score'])->toBeGreaterThanOrEqual(9);
    expect($rows[0]['failed_payments'])->toBe(3);
    expect($rows[0]['wallets_added_7d'])->toBe(2);
});

it('flags high refund rate when >= 0.5 and total >= 2 payments', function (): void {
    $user = User::factory()->client()->create();

    Payment::factory()->success()->create(['payer_id' => $user->id]);
    Payment::factory()->create([
        'payer_id' => $user->id,
        'status' => PaymentStatus::Refunded->value,
        'refunded_at' => now(),
    ]);

    $rows = (new FraudSignalsWidget)->getRows();
    $hit = collect($rows)->firstWhere('user_id', $user->id);

    expect($hit)->not->toBeNull();
    expect($hit['refund_rate'])->toBe(0.5);
});

it('returns empty when no signals trip', function (): void {
    User::factory()->client()->count(2)->create();

    expect((new FraudSignalsWidget)->getRows())->toBe([]);
});
