<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\User;
use App\Services\Whatsapp\WhatsappVerificationService;
use Carbon\CarbonInterface;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

final class StartWhatsappVerification
{
    private const PER_HOUR = 5;

    public function __construct(private readonly WhatsappVerificationService $verifications) {}

    /**
     * A wa.me link with a one-time VERIFY code typed in, for the caller to
     * send from the phone they want verified.
     *
     * @return array{url: string, expiresAt: CarbonInterface}
     */
    public function __invoke(mixed $root, array $args): array
    {
        /** @var User $user */
        $user = Auth::user();

        if (blank(config('messaging.whatsapp.business_number'))) {
            throw new Error('WhatsApp is not available right now. Please try again later.');
        }

        $key = 'whatsapp-verify:'.$user->id;

        if (RateLimiter::tooManyAttempts($key, self::PER_HOUR)) {
            throw new Error('Too many attempts. Please try again in an hour.');
        }
        RateLimiter::hit($key, 3600);

        return $this->verifications->start($user);
    }
}
