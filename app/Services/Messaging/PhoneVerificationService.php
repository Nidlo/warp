<?php

declare(strict_types=1);

namespace App\Services\Messaging;

use App\Models\User;
use App\Services\Auth\AuthService;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Marks a phone number verified once a messaging app has proven the user
 * owns it, through the same path as a code-verified contact change.
 */
class PhoneVerificationService
{
    public function __construct(private readonly AuthService $auth) {}

    /**
     * @param  string  $source  The app that proved ownership, e.g. telegram.
     *
     * @throws ValidationException When another account already holds the number.
     */
    public function markVerified(User $user, string $e164, string $source): User
    {
        $user = $this->auth->applyVerifiedContact($user, 'PHONE', $e164);

        Log::info('Phone verified through a messaging app', ['user_id' => $user->id, 'source' => $source]);

        return $user;
    }
}
