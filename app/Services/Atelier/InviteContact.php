<?php

declare(strict_types=1);

namespace App\Services\Atelier;

use App\Models\User;
use App\Services\Auth\OtpService;
use Illuminate\Validation\ValidationException;

/**
 * The email or phone an invite is sent to, and whether an account may use it.
 */
final readonly class InviteContact
{
    public function __construct(private OtpService $otp) {}

    /** A lowercased email or an E.164 phone, or null when left blank. */
    public function normalize(?string $contact): ?string
    {
        $contact = trim((string) $contact);
        if ($contact === '') {
            return null;
        }

        if (str_contains($contact, '@')) {
            if (filter_var($contact, FILTER_VALIDATE_EMAIL) === false) {
                throw ValidationException::withMessages(['contact' => ['Enter a valid email or phone number.']]);
            }

            return strtolower($contact);
        }

        $phone = $this->otp->normalizePhone($contact);
        if (preg_match('/^\+\d{9,15}$/', $phone) !== 1) {
            throw ValidationException::withMessages(['contact' => ['Enter a valid email or phone number.']]);
        }

        return $phone;
    }

    public function userFor(string $contact): ?User
    {
        return str_contains($contact, '@')
            ? User::query()->where('email', $contact)->first()
            : User::query()->where('phone', $contact)->first();
    }

    /**
     * Whether this account may use an invite: the invitee it was sent to,
     * else the holder of its contact. An invite with neither is open.
     */
    public function isFor(?string $inviteeId, ?string $contact, User $user): bool
    {
        if ($inviteeId !== null) {
            return $inviteeId === $user->id;
        }
        if ($contact === null) {
            return true;
        }

        return str_contains($contact, '@')
            ? strtolower((string) $user->email) === $contact
            : $user->phone === $contact;
    }
}
