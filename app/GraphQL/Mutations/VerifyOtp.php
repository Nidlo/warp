<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Services\Auth\AuthService;
use App\Services\Auth\OtpService;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\Session;

final readonly class VerifyOtp
{
    public function __construct(
        private OtpService $otpService,
        private AuthService $authService,
    ) {}

    /**
     * Legacy phone sign-in for an existing account with no verified email.
     * The session starts, and `requiresEmail` tells the PWA to ask for an
     * email before anything else.
     *
     * @param  array{phone: string, code: string, invitationToken?: ?string}  $args
     * @return array{user: \App\Models\User, isNew: bool, claimedOrdersCount: int, claimedMeasurementsCount: int, pendingRestore: ?array{deletedAt: \Illuminate\Support\Carbon, expiresAt: \Illuminate\Support\Carbon, daysRemaining: int}}
     */
    public function __invoke(mixed $root, array $args): array
    {
        if (! config('auth.otp.legacy_phone_login')) {
            throw new Error(RequestOtp::PHONE_LOGIN_ENDED);
        }

        $phone = trim($args['phone']);
        $code = trim($args['code']);

        if (strlen($code) !== 6 || ! ctype_digit($code)) {
            throw new Error('Verification code must be 6 digits.');
        }

        $result = $this->otpService->verifyOtp($phone, $code);

        if (! $result['success']) {
            throw new Error($result['message']);
        }

        if ($this->authService->legacyPhoneAccount($phone) === null) {
            throw new Error(RequestOtp::USE_EMAIL_INSTEAD);
        }

        $invitationToken = isset($args['invitationToken']) ? trim((string) $args['invitationToken']) : null;
        $invitationToken = $invitationToken === '' ? null : $invitationToken;

        $authResult = $this->authService->findOrCreateByPhone($phone, $invitationToken);
        $user = $authResult['user'];

        // Soft-deleted account still inside its recovery window: stage a
        // pending-restore marker on the (still unauthenticated) session and
        // surface the restore prompt instead of signing the user in. The
        // client then calls restoreAccount or declineRestore.
        if ($authResult['pending_restore']) {
            Session::put(AuthService::PENDING_RESTORE_SESSION_KEY, $user->id);

            $deletedAt = $user->deleted_at ?? now();
            $expiresAt = $deletedAt->copy()->addDays(AuthService::RECOVERY_WINDOW_DAYS);
            $daysRemaining = max(0, (int) floor(now()->diffInDays($expiresAt, false)));

            return [
                'user' => $user,
                'isNew' => false,
                'claimedOrdersCount' => 0,
                'claimedMeasurementsCount' => 0,
                'pendingRestore' => [
                    'deletedAt' => $deletedAt,
                    'expiresAt' => $expiresAt,
                    'daysRemaining' => $daysRemaining,
                ],
            ];
        }

        $this->authService->loginSession($user);

        return [
            'user' => $user,
            'isNew' => $authResult['is_new'],
            'claimedOrdersCount' => $authResult['claimed']['orders'],
            'claimedMeasurementsCount' => $authResult['claimed']['measurements'],
            'pendingRestore' => null,
            'requiresEmail' => true,
        ];
    }
}
