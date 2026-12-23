<?php

declare(strict_types=1);

use App\Enums\ConsentSource;
use App\Models\ContactChannel;
use App\Models\Country;
use App\Models\NotificationConsent;
use App\Models\Order;
use App\Models\User;
use App\Services\Whatsapp\WhatsappInboundHandler;
use App\Services\Whatsapp\WhatsappVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

const START_WHATSAPP = 'mutation { startWhatsappVerification { url expiresAt } }';

beforeEach(function () {
    config([
        'app.frontend_url' => 'https://nidlo.test',
        'messaging.whatsapp.phone_number_id' => '1098',
        'messaging.whatsapp.access_token' => 'token',
        'messaging.whatsapp.business_number' => '+233 30 000 0000',
    ]);
    Cache::forget('active_countries');
    Country::create([
        'name' => 'Ghana', 'iso2' => 'GH', 'iso3' => 'GHA', 'phone_code' => '233',
        'is_active' => true, 'phone_digits' => 10, 'phone_starts_with_zero' => true,
    ]);
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.reply']]])]);
});

function fromWhatsapp(string $text, string $from = '233241234567'): void
{
    app(WhatsappInboundHandler::class)->handle([
        'from' => $from,
        'id' => 'wamid.'.random_int(1, PHP_INT_MAX),
        'type' => 'text',
        'text' => ['body' => $text],
    ]);
}

function whatsappReplies(): array
{
    return Http::recorded()->map(fn ($pair) => $pair[0]['text']['body'])->all();
}

function verifyCode(User $user): string
{
    $url = app(WhatsappVerificationService::class)->start($user)['url'];

    return substr($url, strpos($url, 'VERIFY%20') + 9);
}

it('returns a wa.me link with a one-time code typed in', function () {
    $this->actingAs(User::factory()->create(), 'sanctum')->postJson('/graphql', ['query' => START_WHATSAPP])
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.startWhatsappVerification.url', fn (string $url) => preg_match('#^https://wa\.me/233300000000\?text=VERIFY%20[A-Z2-7]{8}$#', $url) === 1)
        ->assertJsonPath('data.startWhatsappVerification.expiresAt', fn (string $at) => abs(now()->addMinutes(10)->diffInSeconds($at)) < 5);
});

it('limits verification links to five an hour per user', function () {
    $user = User::factory()->create();

    foreach (range(1, 5) as $ignored) {
        $this->actingAs($user, 'sanctum')->postJson('/graphql', ['query' => START_WHATSAPP])->assertJsonMissingPath('errors');
    }

    $this->actingAs($user, 'sanctum')->postJson('/graphql', ['query' => START_WHATSAPP])
        ->assertJsonPath('errors.0.message', 'Too many attempts. Please try again in an hour.');
});

it('verifies the sending number and connects whatsapp', function (string $format) {
    $user = User::factory()->create(['phone' => null, 'phone_verified_at' => null]);
    $code = verifyCode($user);

    fromWhatsapp(sprintf($format, strtolower($code)));

    $channel = $user->contactChannels()->sole();
    expect($user->fresh())->phone->toBe('+233241234567')->phone_verified_at->not->toBeNull()
        ->and($channel->channel->value)->toBe('whatsapp')
        ->and($channel->identifier)->toBe('+233241234567')
        ->and($channel->last_inbound_at)->not->toBeNull()
        ->and(NotificationConsent::query()->where('user_id', $user->id)->sole())
        ->channel->toBe('whatsapp')->granted->toBeTrue()->source->toBe(ConsentSource::Connect)
        ->and(whatsappReplies()[0])->toStartWith('Your phone number is verified');
})->with(['plain' => ['VERIFY %s'], 'lower case and spaces' => ['  verify   %s  ']]);

it('takes the number from the sender, never from the text', function () {
    $user = User::factory()->create(['phone' => null, 'phone_verified_at' => null]);

    fromWhatsapp('VERIFY '.verifyCode($user).' +233209999999', from: '233241234567');

    expect($user->fresh()->phone_verified_at)->toBeNull();
});

it('refuses an expired or reused code', function () {
    $user = User::factory()->create(['phone' => null, 'phone_verified_at' => null]);
    $code = verifyCode($user);
    fromWhatsapp('VERIFY '.$code);

    fromWhatsapp('VERIFY '.$code, from: '233209999999');

    $expired = verifyCode(User::factory()->create());
    $this->travel(11)->minutes();
    fromWhatsapp('VERIFY '.$expired, from: '233208888888');

    expect(ContactChannel::query()->count())->toBe(1)
        ->and(array_slice(whatsappReplies(), 1))->toBe([
            'That code has expired. Get a new one in the Nidlo app.',
            'That code has expired. Get a new one in the Nidlo app.',
        ]);
});

it('stops after five wrong codes an hour from one number', function () {
    $user = User::factory()->create(['phone' => null, 'phone_verified_at' => null]);
    $code = verifyCode($user);

    foreach (range(1, 5) as $ignored) {
        fromWhatsapp('VERIFY AAAAAAAA');
    }
    fromWhatsapp('VERIFY '.$code);

    expect($user->fresh()->phone_verified_at)->toBeNull()
        ->and(last(whatsappReplies()))->toBe('Too many tries. Please try again in an hour.');
});

it('refuses a number verified on another account', function () {
    User::factory()->create(['phone' => '+233241234567', 'phone_verified_at' => now()]);
    $user = User::factory()->create(['phone' => null, 'phone_verified_at' => null]);

    fromWhatsapp('VERIFY '.verifyCode($user));

    expect($user->fresh()->phone_verified_at)->toBeNull()
        ->and($user->contactChannels()->count())->toBe(0)
        ->and(whatsappReplies())->toBe(['This number is linked to another Nidlo account. Contact support.']);
});

it('stops whatsapp messages on STOP and records the consent', function () {
    $user = User::factory()->create();
    $channel = ContactChannel::factory()->whatsapp()->for($user)->create(['identifier' => '+233241234567']);

    fromWhatsapp(' stop ');

    expect($channel->fresh()->stopped_at)->not->toBeNull()
        ->and(NotificationConsent::query()->where('user_id', $user->id)->sole())
        ->channel->toBe('whatsapp')->granted->toBeFalse()->source->toBe(ConsentSource::WhatsappStop)
        ->and(whatsappReplies()[0])->toStartWith('Nidlo will not message you here any more.');
});

it('answers an unlinked number with the sign-up link only', function () {
    $order = Order::factory()->create();

    fromWhatsapp('where is my order '.$order->displayReference(), from: '233207777777');

    expect(whatsappReplies())->toBe(['Welcome to Nidlo. Sign up or sign in at https://nidlo.test/auth to get your order updates here.']);
});

it('records when a linked number last wrote', function () {
    $channel = ContactChannel::factory()->whatsapp()->create(['identifier' => '+233241234567', 'last_inbound_at' => now()->subDays(3)]);

    fromWhatsapp('hello');

    expect($channel->fresh()->last_inbound_at->isToday())->toBeTrue()
        ->and(whatsappReplies()[0])->toContain('Reply STOP');
});
