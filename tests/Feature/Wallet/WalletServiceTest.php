<?php

declare(strict_types=1);

use App\Enums\MomoNetwork;
use App\Enums\PaymentProvider;
use App\Enums\WalletType;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\Payment\GatewayResponse;
use App\Services\Payment\MoolreService;
use App\Services\Payment\PaystackService;
use App\Services\Wallet\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    // addWallet now resolves via the Moolre-then-Paystack chain (BE-C3
    // fix). Default both mocks to success so happy-path tests work; the
    // fallback + both-fail paths live in WalletGatewayChainTest.
    $this->moolreMock = Mockery::mock(MoolreService::class);
    $this->paystackMock = Mockery::mock(PaystackService::class);
    $this->app->instance(MoolreService::class, $this->moolreMock);
    $this->app->instance(PaystackService::class, $this->paystackMock);

    $this->moolreMock->shouldReceive('validateAccount')
        ->andReturnUsing(fn (string $phone, string $network) => new GatewayResponse(
            success: true,
            message: 'Account validated.',
            provider: PaymentProvider::Moolre,
            data: [
                'account_name' => 'KWAME MENSAH',
                'account_number' => $phone,
            ],
        ))
        ->byDefault();

    $this->paystackMock->shouldReceive('resolveAccount')
        ->andReturnUsing(fn (string $accountNumber, string $bankCode) => new GatewayResponse(
            success: true,
            message: 'Account resolved.',
            provider: PaymentProvider::Paystack,
            data: [
                'account_name' => 'KWAME MENSAH',
                'account_number' => $accountNumber,
            ],
        ))
        ->byDefault();

    $this->walletService = app(WalletService::class);
});

it('resolves a MoMo account via Moolre (primary gateway)', function () {
    $this->moolreMock->shouldReceive('validateAccount')
        ->once()
        ->with('+233241234567', 'mtn')
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'Account validated.',
            provider: PaymentProvider::Moolre,
            data: [
                'account_name' => 'KWAME MENSAH',
                'account_number' => '0241234567',
            ],
        ));

    $result = $this->walletService->resolveMomoAccount('+233241234567', MomoNetwork::Mtn);

    expect($result)
        ->toHaveKey('account_name', 'KWAME MENSAH')
        ->toHaveKey('account_number', '0241234567')
        ->toHaveKey('source', 'moolre');
});

it('throws validation error when both gateways fail', function () {
    $this->moolreMock->shouldReceive('validateAccount')
        ->once()
        ->andReturn(GatewayResponse::failed(
            PaymentProvider::Moolre,
            'Moolre down',
        ));
    $this->paystackMock->shouldReceive('resolveAccount')
        ->once()
        ->andReturn(GatewayResponse::failed(
            PaymentProvider::Paystack,
            'Account not found',
        ));

    $this->walletService->resolveMomoAccount('+233241234567', MomoNetwork::Mtn);
})->throws(ValidationException::class);

it('adds and verifies a wallet account', function () {
    $user = User::factory()->create();

    $wallet = $this->walletService->addAndVerifyWallet(
        holder: $user,
        type: WalletType::Momo,
        accountNumber: '+233241234567',
        accountName: 'CLIENT-SUPPLIED IGNORED',
        network: MomoNetwork::Mtn,
    );

    // The stored account_name is the value Paystack returned, not the
    // value the client supplied - that's the whole point of BE-C3.
    expect($wallet)
        ->is_verified->toBeTrue()
        ->is_primary->toBeTrue() // First wallet auto-set as primary
        ->account_number->toBe('+233241234567')
        ->account_name->toBe('KWAME MENSAH')
        ->network->toBe(MomoNetwork::Mtn)
        ->bank_code->toBe('MTN');
});

it('rejects the wallet when both gateways cannot resolve the account', function () {
    $user = User::factory()->create();

    $this->moolreMock->shouldReceive('validateAccount')
        ->once()
        ->andReturn(GatewayResponse::failed(
            PaymentProvider::Moolre,
            'Moolre validation failed',
        ));
    $this->paystackMock->shouldReceive('resolveAccount')
        ->once()
        ->andReturn(GatewayResponse::failed(
            PaymentProvider::Paystack,
            'Account not found',
        ));

    $this->walletService->addAndVerifyWallet(
        holder: $user,
        type: WalletType::Momo,
        accountNumber: '+233241234567',
        accountName: 'KWAME MENSAH',
        network: MomoNetwork::Mtn,
    );
})->throws(ValidationException::class);

it('prevents duplicate wallet accounts', function () {
    $user = User::factory()->create();

    $this->walletService->addAndVerifyWallet(
        holder: $user,
        type: WalletType::Momo,
        accountNumber: '+233241234567',
        accountName: 'KWAME MENSAH',
        network: MomoNetwork::Mtn,
    );

    $this->walletService->addAndVerifyWallet(
        holder: $user,
        type: WalletType::Momo,
        accountNumber: '+233241234567',
        accountName: 'KWAME MENSAH',
        network: MomoNetwork::Mtn,
    );
})->throws(ValidationException::class);

it('sets a wallet as primary and unsets the previous one', function () {
    $user = User::factory()->create();

    $wallet1 = $this->walletService->addAndVerifyWallet(
        holder: $user,
        type: WalletType::Momo,
        accountNumber: '+233241234567',
        accountName: 'KWAME MENSAH',
        network: MomoNetwork::Mtn,
    );

    $wallet2 = $this->walletService->addAndVerifyWallet(
        holder: $user,
        type: WalletType::Momo,
        accountNumber: '+233201234567',
        accountName: 'KWAME MENSAH',
        network: MomoNetwork::Telecel,
    );

    expect($wallet1->is_primary)->toBeTrue();
    expect($wallet2->is_primary)->toBeFalse();

    $this->walletService->setPrimary($wallet2);

    $wallet1->refresh();
    $wallet2->refresh();

    expect($wallet1->is_primary)->toBeFalse();
    expect($wallet2->is_primary)->toBeTrue();
});

it('removes a wallet account', function () {
    $user = User::factory()->create();

    $wallet = $this->walletService->addAndVerifyWallet(
        holder: $user,
        type: WalletType::Momo,
        accountNumber: '+233241234567',
        accountName: 'KWAME MENSAH',
        network: MomoNetwork::Mtn,
    );

    $this->walletService->removeWallet($wallet);

    expect(WalletAccount::find($wallet->id))->toBeNull();
});

// ── removeWallet pending-payout block (BE-NIDLO-WALLET-05) ────────────

it('refuses to remove the only verified wallet when pending payouts exist', function () {
    $designer = User::factory()->designer()->create();
    \App\Models\DesignerProfile::factory()->create(['user_id' => $designer->id]);

    $wallet = $this->walletService->addAndVerifyWallet(
        holder: $designer,
        type: WalletType::Momo,
        accountNumber: '+233241234567',
        accountName: 'KWAME MENSAH',
        network: MomoNetwork::Mtn,
    );

    // A confirmed order with a pending payout - exactly the situation
    // the audit asks us to guard against (designer can't yank the only
    // wallet while money is in flight to it).
    $client = User::factory()->client()->create();
    $order = \App\Models\Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);
    \App\Models\Payout::factory()->create([
        'order_id' => $order->id,
        'designer_id' => $designer->id,
        'status' => 'pending',
    ]);

    expect(fn () => $this->walletService->removeWallet($wallet))
        ->toThrow(\Illuminate\Validation\ValidationException::class);

    // Wallet still exists.
    expect(WalletAccount::find($wallet->id))->not->toBeNull();
});

it('also blocks for processing + wallet_pending payout statuses', function (string $status) {
    $designer = User::factory()->designer()->create();
    \App\Models\DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $wallet = $this->walletService->addAndVerifyWallet(
        holder: $designer,
        type: WalletType::Momo,
        accountNumber: '+233241234567',
        accountName: 'KWAME MENSAH',
        network: MomoNetwork::Mtn,
    );
    $client = User::factory()->client()->create();
    $order = \App\Models\Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);
    \App\Models\Payout::factory()->create([
        'order_id' => $order->id,
        'designer_id' => $designer->id,
        'status' => $status,
    ]);

    expect(fn () => $this->walletService->removeWallet($wallet))
        ->toThrow(\Illuminate\Validation\ValidationException::class);
})->with(['processing', 'wallet_pending']);

it('allows removing the only verified wallet when payouts are all settled', function () {
    $designer = User::factory()->designer()->create();
    \App\Models\DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $wallet = $this->walletService->addAndVerifyWallet(
        holder: $designer,
        type: WalletType::Momo,
        accountNumber: '+233241234567',
        accountName: 'KWAME MENSAH',
        network: MomoNetwork::Mtn,
    );
    $client = User::factory()->client()->create();
    $order = \App\Models\Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);
    // Past payouts, both terminal statuses - no block.
    \App\Models\Payout::factory()->create([
        'order_id' => $order->id,
        'designer_id' => $designer->id,
        'status' => 'success',
    ]);
    \App\Models\Payout::factory()->create([
        'order_id' => $order->id,
        'designer_id' => $designer->id,
        'status' => 'failed',
    ]);

    $this->walletService->removeWallet($wallet);
    expect(WalletAccount::find($wallet->id))->toBeNull();
});

it('allows removing a non-only wallet even with pending payouts (other verified wallet remains)', function () {
    $designer = User::factory()->designer()->create();
    \App\Models\DesignerProfile::factory()->create(['user_id' => $designer->id]);

    $primary = $this->walletService->addAndVerifyWallet(
        holder: $designer,
        type: WalletType::Momo,
        accountNumber: '+233241234567',
        accountName: 'First',
        network: MomoNetwork::Mtn,
    );
    $secondary = $this->walletService->addAndVerifyWallet(
        holder: $designer,
        type: WalletType::Momo,
        accountNumber: '+233201234567',
        accountName: 'Second',
        network: MomoNetwork::Telecel,
    );

    $client = User::factory()->client()->create();
    $order = \App\Models\Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);
    \App\Models\Payout::factory()->create([
        'order_id' => $order->id,
        'designer_id' => $designer->id,
        'status' => 'pending',
    ]);

    // Removing the secondary wallet is fine - primary is still verified.
    $this->walletService->removeWallet($secondary);
    expect(WalletAccount::find($secondary->id))->toBeNull();
    expect(WalletAccount::find($primary->id))->not->toBeNull();
});

it('promotes another wallet when primary is removed', function () {
    $user = User::factory()->create();

    $wallet1 = $this->walletService->addAndVerifyWallet(
        holder: $user,
        type: WalletType::Momo,
        accountNumber: '+233241234567',
        accountName: 'First',
        network: MomoNetwork::Mtn,
    );

    $wallet2 = $this->walletService->addAndVerifyWallet(
        holder: $user,
        type: WalletType::Momo,
        accountNumber: '+233201234567',
        accountName: 'Second',
        network: MomoNetwork::Telecel,
    );

    expect($wallet1->is_primary)->toBeTrue();

    $this->walletService->removeWallet($wallet1);

    $wallet2->refresh();
    expect($wallet2->is_primary)->toBeTrue();
});
