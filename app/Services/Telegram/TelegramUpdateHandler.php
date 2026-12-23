<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Enums\ConsentSource;
use App\Enums\ContactChannelType;
use App\Models\ContactChannel;
use App\Models\Order;
use App\Models\User;
use App\Services\Auth\PhoneValidationService;
use App\Services\Messaging\ConsentRecorder;
use App\Services\Messaging\PhoneVerificationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Acts on one verified, de-duplicated Telegram update from a private chat.
 */
class TelegramUpdateHandler
{
    public const SHARE_LABEL = 'Share my number';

    private const CONTACT_ATTEMPTS_PER_HOUR = 5;

    private const ORDERS_SHOWN = 5;

    public function __construct(
        private readonly TelegramClient $telegram,
        private readonly TelegramLinkService $links,
        private readonly ConsentRecorder $consents,
        private readonly PhoneVerificationService $phones,
        private readonly PhoneValidationService $phoneValidation,
    ) {}

    /** @param  array<string, mixed>  $update */
    public function handle(array $update): void
    {
        $message = $update['message'] ?? null;
        $chatId = is_array($message) ? ($message['chat']['id'] ?? null) : null;

        if (! is_int($chatId) || ($message['chat']['type'] ?? null) !== 'private') {
            return;
        }

        $chat = (string) $chatId;

        if (is_array($message['contact'] ?? null)) {
            $this->onContact($chat, $message);

            return;
        }

        $text = trim((string) ($message['text'] ?? ''));

        if (preg_match('/^\/start(?:@\w+)?\s+(\S+)$/', $text, $match) === 1) {
            $this->onStartWithToken($chat, $message, $match[1]);

            return;
        }

        $channel = $this->activeChannel($chat);

        if ($channel === null) {
            $this->reply($chat, 'Welcome to Nidlo. Sign up or sign in at '.$this->appUrl('/auth').', then tap "Connect Telegram" in the app to link this chat.');

            return;
        }

        preg_match('/^\/(\w+)(?:@\w+)?(?:\s+(.+))?$/s', $text, $command);

        match (strtolower($command[1] ?? '')) {
            'orders' => $this->onOrders($chat, $channel->user),
            'order' => $this->onOrder($chat, $channel->user, trim($command[2] ?? '')),
            'stop' => $this->onStop($chat, $channel),
            default => $this->onHelp($chat),
        };
    }

    private function onHelp(string $chat): void
    {
        $this->reply($chat, implode("\n", [
            'Nidlo on Telegram:',
            '/orders - your latest orders',
            '/order NID-XXXXXXXX - one order',
            '/stop - stop Nidlo messages here',
            'Payments and account changes are in the app: '.$this->appUrl('/'),
        ]));
    }

    private function onOrders(string $chat, User $user): void
    {
        $orders = $this->ordersOf($user)->latest()->limit(self::ORDERS_SHOWN)->get();

        if ($orders->isEmpty()) {
            $this->reply($chat, 'You have no orders yet.');

            return;
        }

        $this->reply(
            $chat,
            "Your latest orders:\n".$orders->map(fn (Order $order) => $this->orderLine($order))->implode("\n"),
            TelegramClient::linkButtons($orders->map(fn (Order $order) => [
                'Open '.$order->displayReference(),
                $this->appUrl('/orders/'.$order->id),
            ])->all()),
        );
    }

    private function onOrder(string $chat, User $user, string $reference): void
    {
        $order = null;

        if (preg_match('/^(?:NID-)?([0-9a-f]{8})$/i', $reference, $match) === 1) {
            $suffix = strtolower($match[1]);
            $id = $this->ordersOf($user)->pluck('id')->first(fn (string $id) => str_ends_with($id, $suffix));
            $order = $id === null ? null : Order::query()->find($id);
        }

        if ($order === null) {
            $this->reply($chat, 'Order not found.');

            return;
        }

        $this->reply(
            $chat,
            $this->orderLine($order),
            TelegramClient::linkButtons([['Open '.$order->displayReference(), $this->appUrl('/orders/'.$order->id)]]),
        );
    }

    private function onStop(string $chat, ContactChannel $channel): void
    {
        DB::transaction(function () use ($channel): void {
            $channel->forceFill(['stopped_at' => now()])->save();
            $this->consents->record($channel->user, null, ContactChannelType::Telegram->value, false, ConsentSource::TelegramStop);
        });

        $this->reply($chat, 'Nidlo will not message you here any more. To turn Telegram back on, tap "Connect Telegram" in the app.');
    }

    /** @return Builder<Order> */
    private function ordersOf(User $user): Builder
    {
        return Order::query()->where(fn ($query) => $query
            ->where('client_id', $user->id)
            ->orWhere('designer_id', $user->id));
    }

    private function orderLine(Order $order): string
    {
        return $order->displayReference().': '.ucwords(str_replace('_', ' ', $order->status->value));
    }

    private function activeChannel(string $chat): ?ContactChannel
    {
        return ContactChannel::query()
            ->active()
            ->where('channel', ContactChannelType::Telegram)
            ->where('identifier', $chat)
            ->first();
    }

    private function appUrl(string $path): string
    {
        return rtrim((string) config('app.frontend_url'), '/').$path;
    }

    /** @param  array<string, mixed>  $message */
    private function onStartWithToken(string $chat, array $message, string $token): void
    {
        $user = $this->links->consume($token);

        if ($user === null) {
            $this->reply($chat, 'This link has expired. Open Nidlo and tap "Connect Telegram" again.');

            return;
        }

        $linkedElsewhere = ContactChannel::query()
            ->where('channel', ContactChannelType::Telegram)
            ->where('identifier', $chat)
            ->where('user_id', '!=', $user->id)
            ->exists();

        if ($linkedElsewhere) {
            $this->reply($chat, 'This Telegram account is already linked to another Nidlo account. Contact support.');

            return;
        }

        $username = $message['from']['username'] ?? null;

        DB::transaction(function () use ($user, $chat, $username): void {
            ContactChannel::query()->updateOrCreate(
                ['user_id' => $user->id, 'channel' => ContactChannelType::Telegram],
                [
                    'identifier' => $chat,
                    'metadata' => is_string($username) ? ['username' => $username] : null,
                    'verified_at' => now(),
                    'stopped_at' => null,
                    'consent_source' => ConsentSource::Connect->value,
                ],
            );
            $this->consents->record($user, null, ContactChannelType::Telegram->value, true, ConsentSource::Connect);
        });

        if ($user->phone_verified_at !== null) {
            $this->reply($chat, 'Telegram is connected to your Nidlo account.');

            return;
        }

        $this->reply(
            $chat,
            'Telegram is connected to your Nidlo account. Tap "'.self::SHARE_LABEL.'" to verify your phone number.',
            TelegramClient::shareContactKeyboard(self::SHARE_LABEL),
        );
    }

    /**
     * Only the sender's own contact counts: Telegram sets contact.user_id to
     * the sender's id when it comes from the share button, and to someone
     * else's (or nothing) for a forwarded or typed card.
     *
     * @param  array<string, mixed>  $message
     */
    private function onContact(string $chat, array $message): void
    {
        $channel = $this->activeChannel($chat);

        if ($channel === null) {
            $this->reply($chat, 'Open Nidlo and tap "Connect Telegram" first.');

            return;
        }

        if (RateLimiter::tooManyAttempts('telegram-contact:'.$chat, self::CONTACT_ATTEMPTS_PER_HOUR)) {
            $this->reply($chat, 'Too many tries. Please try again in an hour.');

            return;
        }
        RateLimiter::hit('telegram-contact:'.$chat, 3600);

        $contact = $message['contact'];
        $senderId = $message['from']['id'] ?? null;

        if (! is_int($senderId) || ($contact['user_id'] ?? null) !== $senderId) {
            $this->reply($chat, 'Please share your own number using the button.');

            return;
        }

        $phone = '+'.preg_replace('/\D/', '', (string) ($contact['phone_number'] ?? ''));

        if (! $this->phoneValidation->isValid($phone)) {
            $this->reply($chat, 'Nidlo does not support this phone number yet.', TelegramClient::removeKeyboard());

            return;
        }

        try {
            $this->phones->markVerified($channel->user, $phone, ContactChannelType::Telegram->value);
        } catch (ValidationException) {
            $this->reply($chat, 'This number is linked to another Nidlo account. Contact support.', TelegramClient::removeKeyboard());

            return;
        }

        $this->reply($chat, 'Your phone number is verified. You can close this chat.', TelegramClient::removeKeyboard());
    }

    /** @param  array<string, mixed>|null  $markup */
    private function reply(string $chat, string $text, ?array $markup = null): void
    {
        try {
            $this->telegram->sendMessage($chat, $text, $markup);
        } catch (TelegramException) {
            // The client already logged the status; the update itself was handled.
        }
    }
}
