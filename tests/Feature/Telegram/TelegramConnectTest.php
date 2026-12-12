<?php

declare(strict_types=1);

use App\Enums\ConsentSource;
use App\Models\ContactChannel;
use App\Models\Country;
use App\Models\NotificationConsent;
use App\Models\User;
use App\Services\Telegram\TelegramLinkService;
use App\Services\Telegram\TelegramUpdateHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

const START_LINK = 'mutation { startTelegramLink { url expiresAt } }';

beforeEach(function () {
    config([
        'messaging.telegram.bot_token' => '123:abc',
        'messaging.telegram.bot_username' => 'NidloBot',
    ]);
    Cache::forget('active_countries');
    Country::create([
        'name' => 'Ghana', 'iso2' => 'GH', 'iso3' => 'GHA', 'phone_code' => '233',
        'is_active' => true, 'phone_digits' => 10, 'phone_starts_with_zero' => true,
    ]);
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
});

function telegramMessage(array $message, int $from = 777): array
{
    return ['update_id' => random_int(1, PHP_INT_MAX), 'message' => array_merge([
        'message_id' => 1,
        'from' => ['id' => $from, 'username' => 'amaowusu'],
        'chat' => ['id' => $from, 'type' => 'private'],
    ], $message)];
}

function telegramReplies(): array
{
    return Http::recorded()->map(fn ($pair) => $pair[0]['text'])->all();
}

function linkToken(User $user): string
{
    $url = app(TelegramLinkService::class)->start($user)['url'];

    return substr($url, strpos($url, 'start=') + 6);
}

it('returns a one-time t.me link that expires in ten minutes', function () {
    $user = User::factory()->create();

    $this->actingAs($user, 'sanctum')->postJson('/graphql', ['query' => START_LINK])
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.startTelegramLink.url', fn (string $url) => preg_match('#^https://t\.me/NidloBot\?start=[a-f0-9]{32}$#', $url) === 1)
        ->assertJsonPath('data.startTelegramLink.expiresAt', fn (string $at) => abs(now()->addMinutes(10)->diffInSeconds($at)) < 5);
});

it('limits link requests to five an hour per user', function () {
    $user = User::factory()->create();

    foreach (range(1, 5) as $ignored) {
        $this->actingAs($user, 'sanctum')->postJson('/graphql', ['query' => START_LINK])->assertJsonMissingPath('errors');
    }

    $this->actingAs($user, 'sanctum')->postJson('/graphql', ['query' => START_LINK])
        ->assertJsonPath('errors.0.message', 'Too many attempts. Please try again in an hour.');
});

it('connects the chat on start and offers the share button', function () {
    $user = User::factory()->create(['phone' => null, 'phone_verified_at' => null]);

    app(TelegramUpdateHandler::class)->handle(telegramMessage(['text' => '/start '.linkToken($user)]));

    $channel = $user->contactChannels()->sole();
    expect($channel->identifier)->toBe('777')
        ->and($channel->metadata)->toBe(['username' => 'amaowusu'])
        ->and($channel->verified_at)->not->toBeNull()
        ->and(NotificationConsent::query()->where('user_id', $user->id)->sole())
        ->channel->toBe('telegram')->granted->toBeTrue()->source->toBe(ConsentSource::Connect);

    Http::assertSent(fn (Request $request) => str_contains($request['text'], 'Telegram is connected')
        && $request['reply_markup']['keyboard'][0][0]['request_contact'] === true);
});

it('verifies the phone from the user\'s own shared contact without an sms', function () {
    $user = User::factory()->create(['phone' => null, 'phone_verified_at' => null]);
    $handler = app(TelegramUpdateHandler::class);
    $handler->handle(telegramMessage(['text' => '/start '.linkToken($user)]));

    $handler->handle(telegramMessage(['contact' => ['phone_number' => '233241234567', 'user_id' => 777]]));

    expect($user->fresh())->phone->toBe('+233241234567')->phone_verified_at->not->toBeNull()
        ->and(telegramReplies())->toContain('Your phone number is verified. You can close this chat.');
});

it('refuses a reused link', function () {
    $user = User::factory()->create();
    $token = linkToken($user);
    $handler = app(TelegramUpdateHandler::class);

    $handler->handle(telegramMessage(['text' => '/start '.$token]));
    $handler->handle(telegramMessage(['text' => '/start '.$token], from: 888));

    expect(ContactChannel::query()->count())->toBe(1)
        ->and(telegramReplies())->toContain('This link has expired. Open Nidlo and tap "Connect Telegram" again.');
});

it('expires an unused link after ten minutes', function () {
    $token = linkToken(User::factory()->create());
    $this->travel(11)->minutes();

    app(TelegramUpdateHandler::class)->handle(telegramMessage(['text' => '/start '.$token]));

    expect(ContactChannel::query()->count())->toBe(0)
        ->and(telegramReplies())->toContain('This link has expired. Open Nidlo and tap "Connect Telegram" again.');
});

it('refuses a forwarded or foreign contact card', function (?int $contactUserId) {
    $user = User::factory()->create(['phone' => null, 'phone_verified_at' => null]);
    $handler = app(TelegramUpdateHandler::class);
    $handler->handle(telegramMessage(['text' => '/start '.linkToken($user)]));

    $handler->handle(telegramMessage(['contact' => array_filter(['phone_number' => '+233241234567', 'user_id' => $contactUserId])]));

    expect($user->fresh()->phone_verified_at)->toBeNull()
        ->and(telegramReplies())->toContain('Please share your own number using the button.');
})->with(['someone else' => [555], 'no telegram account' => [null]]);

it('refuses a number verified on another account', function () {
    User::factory()->create(['phone' => '+233241234567', 'phone_verified_at' => now()]);
    $user = User::factory()->create(['phone' => null, 'phone_verified_at' => null]);
    $handler = app(TelegramUpdateHandler::class);
    $handler->handle(telegramMessage(['text' => '/start '.linkToken($user)]));

    $handler->handle(telegramMessage(['contact' => ['phone_number' => '+233241234567', 'user_id' => 777]]));

    expect($user->fresh()->phone_verified_at)->toBeNull()
        ->and(telegramReplies())->toContain('This number is linked to another Nidlo account. Contact support.');
});

it('refuses a chat already linked to another account', function () {
    $owner = User::factory()->create();
    ContactChannel::factory()->for($owner)->create(['identifier' => '777']);
    $user = User::factory()->create();

    app(TelegramUpdateHandler::class)->handle(telegramMessage(['text' => '/start '.linkToken($user)]));

    expect($user->contactChannels()->count())->toBe(0)
        ->and(telegramReplies())->toContain('This Telegram account is already linked to another Nidlo account. Contact support.');
});

it('limits contact attempts to five an hour per chat', function () {
    $user = User::factory()->create(['phone' => null, 'phone_verified_at' => null]);
    $handler = app(TelegramUpdateHandler::class);
    $handler->handle(telegramMessage(['text' => '/start '.linkToken($user)]));

    foreach (range(1, 5) as $ignored) {
        $handler->handle(telegramMessage(['contact' => ['phone_number' => '+233241234567', 'user_id' => 1]]));
    }
    $handler->handle(telegramMessage(['contact' => ['phone_number' => '+233241234567', 'user_id' => 777]]));

    expect($user->fresh()->phone_verified_at)->toBeNull()
        ->and(telegramReplies())->toContain('Too many tries. Please try again in an hour.');
});
