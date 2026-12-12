<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

use App\Enums\ConsentSource;
use App\Enums\ContactChannelType;
use App\Models\ContactChannel;
use App\Models\User;
use App\Services\Auth\PhoneValidationService;
use App\Services\Messaging\ConsentRecorder;
use App\Services\Messaging\PhoneVerificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Acts on one de-duplicated message a user sent to the Nidlo number. The
 * sender's number always comes from Meta's `from` field, never from the
 * message text.
 */
class WhatsappInboundHandler
{
    private const WRONG_CODES_PER_HOUR = 5;

    public function __construct(
        private readonly WhatsappClient $whatsapp,
        private readonly WhatsappVerificationService $verifications,
        private readonly ConsentRecorder $consents,
        private readonly PhoneVerificationService $phones,
        private readonly PhoneValidationService $phoneValidation,
    ) {}

    /** @param  array<string, mixed>  $message */
    public function handle(array $message): void
    {
        $phone = '+'.preg_replace('/\D/', '', (string) ($message['from'] ?? ''));
        $text = trim((string) ($message['text']['body'] ?? ''));

        $channel = ContactChannel::query()
            ->where('channel', ContactChannelType::Whatsapp)
            ->where('identifier', $phone)
            ->first();
        $channel?->forceFill(['last_inbound_at' => now()])->save();

        if (preg_match('/^verify\s+([a-z2-7]{8})$/i', $text, $match) === 1) {
            $this->onVerify($phone, $match[1]);

            return;
        }

        if ($channel === null || $channel->verified_at === null) {
            $this->reply($phone, 'Welcome to Nidlo. Sign up or sign in at '.$this->appUrl('/auth').' to get your order updates here.');

            return;
        }

        if (strcasecmp($text, 'stop') === 0) {
            $this->onStop($phone, $channel);

            return;
        }

        $this->reply($phone, 'Nidlo sends your order updates here. Open the app for everything else: '.$this->appUrl('/').' Reply STOP to turn these messages off.');
    }

    private function onVerify(string $phone, string $code): void
    {
        $limiterKey = 'whatsapp-verify-code:'.$phone;

        if (RateLimiter::tooManyAttempts($limiterKey, self::WRONG_CODES_PER_HOUR)) {
            $this->reply($phone, 'Too many tries. Please try again in an hour.');

            return;
        }

        $user = $this->verifications->consume($code);

        if ($user === null) {
            RateLimiter::hit($limiterKey, 3600);
            $this->reply($phone, 'That code has expired. Get a new one in the Nidlo app.');

            return;
        }

        if (! $this->phoneValidation->isValid($phone)) {
            $this->reply($phone, 'Nidlo does not support this phone number yet.');

            return;
        }

        $linkedElsewhere = ContactChannel::query()
            ->where('channel', ContactChannelType::Whatsapp)
            ->where('identifier', $phone)
            ->where('user_id', '!=', $user->id)
            ->exists();

        $taken = 'This number is linked to another Nidlo account. Contact support.';

        if ($linkedElsewhere) {
            $this->reply($phone, $taken);

            return;
        }

        try {
            DB::transaction(fn () => $this->connect($user, $phone));
        } catch (ValidationException) {
            $this->reply($phone, $taken);

            return;
        }

        $this->reply($phone, 'Your phone number is verified and Nidlo will send your order updates here. Reply STOP at any time to turn them off.');
    }

    private function connect(User $user, string $phone): void
    {
        $this->phones->markVerified($user, $phone, ContactChannelType::Whatsapp->value);

        ContactChannel::query()->updateOrCreate(
            ['user_id' => $user->id, 'channel' => ContactChannelType::Whatsapp],
            [
                'identifier' => $phone,
                'verified_at' => now(),
                'stopped_at' => null,
                'last_inbound_at' => now(),
                'consent_source' => ConsentSource::Connect->value,
            ],
        );

        $this->consents->record($user, null, ContactChannelType::Whatsapp->value, true, ConsentSource::Connect);
    }

    private function onStop(string $phone, ContactChannel $channel): void
    {
        if ($channel->stopped_at !== null) {
            $this->reply($phone, 'Nidlo messages on WhatsApp are already off.');

            return;
        }

        DB::transaction(function () use ($channel): void {
            $channel->forceFill(['stopped_at' => now()])->save();
            $this->consents->record($channel->user, null, ContactChannelType::Whatsapp->value, false, ConsentSource::WhatsappStop);
        });

        $this->reply($phone, 'Nidlo will not message you here any more. To turn WhatsApp back on, tap "Verify on WhatsApp" in the app.');
    }

    private function reply(string $phone, string $text): void
    {
        try {
            $this->whatsapp->sendText($phone, $text);
        } catch (WhatsappException) {
            // The client already logged the status; the message itself was handled.
        }
    }

    private function appUrl(string $path): string
    {
        return rtrim((string) config('app.frontend_url'), '/').$path;
    }
}
