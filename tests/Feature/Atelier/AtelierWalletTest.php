<?php

declare(strict_types=1);

use App\Enums\FeatureKey;
use App\Enums\MomoNetwork;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Enums\WalletType;
use App\Http\Middleware\ResolveActiveContext;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\Atelier\AtelierService;
use App\Services\FeatureSwitches;
use App\Services\Payment\GatewayResponse;
use App\Services\Payment\MoolreService;
use App\Services\Payment\PaymentGatewayManager;
use App\Services\Payment\PayoutService;
use App\Services\Payment\PaystackService;
use App\Services\Wallet\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['fees.auto_payout' => true]);

    $this->moolre = Mockery::mock(MoolreService::class);
    $this->moolre->shouldReceive('provider')->andReturn(PaymentProvider::Moolre);
    $this->moolre->shouldReceive('supportsMethod')->andReturn(true);
    $this->moolre->shouldReceive('validateAccount')->andReturnUsing(fn (string $phone): GatewayResponse => new GatewayResponse(
        success: true,
        message: 'Account validated.',
        provider: PaymentProvider::Moolre,
        data: ['account_name' => 'KENTE HOUSE', 'account_number' => $phone],
    ));
    $paystack = Mockery::mock(PaystackService::class);
    $paystack->shouldReceive('provider')->andReturn(PaymentProvider::Paystack);
    $this->app->instance(MoolreService::class, $this->moolre);
    $this->app->instance(PaystackService::class, $paystack);
    $this->app->instance(PaymentGatewayManager::class, new PaymentGatewayManager(moolre: $this->moolre, paystack: $paystack));

    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);
    $this->owner = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $this->owner->id]);
    $this->atelier = app(AtelierService::class)->create($this->owner, ['name' => 'Kente House']);
    $this->personalAccount = WalletAccount::factory()->primary()->mtn()->create(['user_id' => $this->owner->id, 'account_number' => '+233241111111']);
    $this->client = User::factory()->client()->create();
});

function paidAtelierOrder(Organization $atelier, User $client, int $amount = 25000): Payment
{
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $atelier->owner_id,
        'organization_id' => $atelier->id,
        'confirmed_price' => $amount,
    ]);

    return Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => $amount,
        'status' => PaymentStatus::Success,
        'provider' => PaymentProvider::Moolre,
    ]);
}

function atelierAccount(Organization $atelier, string $phone = '+233242222222'): WalletAccount
{
    return WalletAccount::factory()->primary()->mtn()->create([
        'user_id' => null,
        'organization_id' => $atelier->id,
        'account_number' => $phone,
    ]);
}

function expectTransferTo(object $moolre, string $phone): void
{
    $moolre->shouldReceive('initiateTransfer')
        ->once()
        ->withArgs(fn (...$args): bool => in_array($phone, $args, true))
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'Transfer initiated.',
            provider: PaymentProvider::Moolre,
            providerReference: 'TXN-ATELIER',
            providerStatus: 'pending',
        ));
}

function walletGql(User $user, string $query, array $variables = [], ?string $context = null): TestResponse
{
    $headers = ['Referer' => 'http://localhost:3000/', 'Origin' => 'http://localhost:3000'];
    if ($context !== null) {
        $headers[ResolveActiveContext::HEADER] = $context;
    }

    return test()->actingAs($user, 'web')->withHeaders($headers)->postJson('/graphql', ['query' => $query, 'variables' => $variables]);
}

it('pays an atelier order out to the atelier account, never the owner personal one', function (): void {
    atelierAccount($this->atelier);
    expectTransferTo($this->moolre, '+233242222222');

    $payout = app(PayoutService::class)->processInstantPayout(paidAtelierOrder($this->atelier, $this->client));

    expect($payout->status)->toBe(PayoutStatus::Processing)
        ->and($payout->recipient_phone)->toBe('+233242222222')
        ->and($payout->designer_id)->toBe($this->owner->id)
        ->and($payout->net_amount)->toBe(22500)
        ->and($this->atelier->refresh()->balanceInt)->toBe(0)
        ->and($this->owner->refresh()->transactions()->count())->toBe(0);
});

it('holds the payout in the atelier wallet until the atelier verifies an account', function (): void {
    $payout = app(PayoutService::class)->processInstantPayout(paidAtelierOrder($this->atelier, $this->client));

    expect($payout->status)->toBe(PayoutStatus::WalletPending)
        ->and($this->atelier->refresh()->balanceInt)->toBe(22500)
        ->and($this->owner->refresh()->balanceInt)->toBe(0);

    expectTransferTo($this->moolre, '+233243333333');
    app(WalletService::class)->addAndVerifyWallet(
        holder: $this->atelier,
        type: WalletType::Momo,
        accountNumber: '+233243333333',
        accountName: 'ignored',
        network: MomoNetwork::Mtn,
    );

    expect($payout->refresh()->status)->toBe(PayoutStatus::Processing)
        ->and($payout->recipient_phone)->toBe('+233243333333')
        ->and($this->atelier->refresh()->balanceInt)->toBe(0);
});

it('never releases an atelier payout to the owner personal account', function (): void {
    $payout = app(PayoutService::class)->processInstantPayout(paidAtelierOrder($this->atelier, $this->client));
    $this->moolre->shouldNotReceive('initiateTransfer');

    expect(app(PayoutService::class)->processWalletPendingPayouts($this->owner->id))->toBe([])
        ->and($payout->refresh()->status)->toBe(PayoutStatus::WalletPending);
});

it('lets the owner add a payout account for the atelier inside the atelier', function (): void {
    $add = 'mutation { addWalletAccount(input: { accountNumber: "+233244444444", accountName: "x", network: "mtn" }) { userId accountNumber isPrimary } }';

    walletGql($this->owner, $add, [], 'organization:'.$this->atelier->id)
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.addWalletAccount.userId', null)
        ->assertJsonPath('data.addWalletAccount.isPrimary', true);

    expect($this->atelier->primaryWalletAccount()->value('account_number'))->toBe('+233244444444')
        ->and($this->owner->walletAccounts()->pluck('account_number')->all())->toBe(['+233241111111']);
});

it('lists the atelier accounts inside the atelier and the personal ones outside it', function (?string $context, string $expected): void {
    atelierAccount($this->atelier);
    $context = $context === null ? null : 'organization:'.$this->atelier->id;

    walletGql($this->owner, '{ myWalletAccounts { accountNumber } }', [], $context)
        ->assertJsonPath('data.myWalletAccounts', [['accountNumber' => $expected]]);
})->with([
    'personal' => [null, '+233241111111'],
    'atelier' => ['atelier', '+233242222222'],
]);

it('refuses the atelier payout accounts to a member who is not the owner', function (): void {
    $member = User::factory()->designer()->create();
    OrganizationMember::create(['organization_id' => $this->atelier->id, 'user_id' => $member->id, 'joined_at' => now()]);

    walletGql($member, '{ myWalletAccounts { accountNumber } }', [], 'organization:'.$this->atelier->id)
        ->assertJsonPath('errors.0.message', AtelierService::OWNER_ONLY);
});

it('refuses to remove the owner personal account from inside the atelier', function (): void {
    walletGql($this->owner, 'mutation ($id: ID!) { removeWalletAccount(walletAccountId: $id) }', ['id' => $this->personalAccount->id], 'organization:'.$this->atelier->id)
        ->assertJsonPath('errors.0.extensions.validation.wallet.0', 'This wallet account does not belong to you.');

    expect(WalletAccount::query()->whereKey($this->personalAccount->id)->exists())->toBeTrue();
});

it('keeps atelier payouts and orders out of the owner personal earnings dashboard', function (): void {
    app(PayoutService::class)->processInstantPayout(paidAtelierOrder($this->atelier, $this->client));
    expect(Payout::query()->count())->toBe(1);

    walletGql($this->owner, '{ designerEarningsDashboard { recent { id } buckets { allTime { count } } } }')
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.designerEarningsDashboard.recent', [])
        ->assertJsonPath('data.designerEarningsDashboard.buckets.*.allTime.count', [0, 0, 0, 0, 0]);
});
