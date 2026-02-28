<?php

declare(strict_types=1);

use App\Enums\MomoNetwork;
use App\Enums\PaymentProvider;
use App\Enums\WalletType;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\Payment\GatewayResponse;
use App\Services\Payment\PaymentGatewayManager;
use App\Services\Payment\PayoutService;
use App\Services\Payment\PaystackService;
use App\Services\Wallet\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->paystackMock = Mockery::mock(PaystackService::class);
    $this->app->instance(PaystackService::class, $this->paystackMock);

    $this->walletService = app(WalletService::class);
});

it('resolves a MoMo account via Paystack', function () {
    $this->paystackMock->shouldReceive('resolveAccount')
        ->once()
        ->with('+233241234567', 'MTN')
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'Account resolved.',
            provider: PaymentProvider::Paystack,
            data: [
                'account_name' => 'KWAME MENSAH',
                'account_number' => '0241234567',
            ],
        ));

    $result = $this->walletService->resolveMomoAccount('+233241234567', MomoNetwork::Mtn);

    expect($result)
        ->toHaveKey('account_name', 'KWAME MENSAH')
        ->toHaveKey('account_number', '0241234567');
});

it('throws validation error when resolve fails', function () {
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

    $this->paystackMock->shouldReceive('resolveAccount')->never();

    $wallet = $this->walletService->addAndVerifyWallet(
        user: $user,
        type: WalletType::Momo,
        accountNumber: '+233241234567',
        accountName: 'KWAME MENSAH',
        network: MomoNetwork::Mtn,
    );

    expect($wallet)
        ->is_verified->toBeTrue()
        ->is_primary->toBeTrue() // First wallet auto-set as primary
        ->account_number->toBe('+233241234567')
        ->account_name->toBe('KWAME MENSAH')
        ->network->toBe(MomoNetwork::Mtn)
        ->bank_code->toBe('MTN');
});

it('prevents duplicate wallet accounts', function () {
    $user = User::factory()->create();

    $this->walletService->addAndVerifyWallet(
        user: $user,
        type: WalletType::Momo,
        accountNumber: '+233241234567',
        accountName: 'KWAME MENSAH',
        network: MomoNetwork::Mtn,
    );

    $this->walletService->addAndVerifyWallet(
        user: $user,
        type: WalletType::Momo,
        accountNumber: '+233241234567',
        accountName: 'KWAME MENSAH',
        network: MomoNetwork::Mtn,
    );
})->throws(ValidationException::class);

it('sets a wallet as primary and unsets the previous one', function () {
    $user = User::factory()->create();

    $wallet1 = $this->walletService->addAndVerifyWallet(
        user: $user,
        type: WalletType::Momo,
        accountNumber: '+233241234567',
        accountName: 'KWAME MENSAH',
        network: MomoNetwork::Mtn,
    );

    $wallet2 = $this->walletService->addAndVerifyWallet(
        user: $user,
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
        user: $user,
        type: WalletType::Momo,
        accountNumber: '+233241234567',
        accountName: 'KWAME MENSAH',
        network: MomoNetwork::Mtn,
    );

    $this->walletService->removeWallet($wallet);

    expect(WalletAccount::find($wallet->id))->toBeNull();
});

it('promotes another wallet when primary is removed', function () {
    $user = User::factory()->create();

    $wallet1 = $this->walletService->addAndVerifyWallet(
        user: $user,
        type: WalletType::Momo,
        accountNumber: '+233241234567',
        accountName: 'First',
        network: MomoNetwork::Mtn,
    );

    $wallet2 = $this->walletService->addAndVerifyWallet(
        user: $user,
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
