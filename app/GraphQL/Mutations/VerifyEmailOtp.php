<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Services\Auth\AuthService;
use App\Services\Auth\OtpService;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\Session;

final readonly class VerifyEmailOtp
{
    public function __construct(
        private OtpService $otpService,
        private AuthService $authService,
    ) {}

    /**
     * Mirror of VerifyOtp for the email channel. The OTP itself proves
     * the caller controls the inbox, so on a successful verify we mint
     * or sign in the user with `findOrCreateByEmail`.
     *
     * @param  array{email: string, code: string, invitationToken?: ?string}  $args
     * @return array{token: ?string, user: \App\Models\User, isNew: bool, claimedOrdersCount: int, claimedMeasurementsCount: int, pendingRestore: ?array{deletedAt: \Illuminate\Support\Carbon, expiresAt: \Illuminate\Support\Carbon, daysRemaining: int}}
     */
    public function __invoke(mixed $root, array $args): array
    {
        $email = trim($args['email']);
        $code = trim($args['code']);

        if (strlen($code) !== 6 || ! ctype_digit($code)) {
            throw new Error('Verification code must be 6 digits.');
        }

        $result = $this->otpService->verifyEmailOtp($email, $code);

        if (! $result['success']) {
            throw new Error($result['message']);
        }

        $invitationToken = isset($args['invitationToken']) ? trim((string) $args['invitationToken']) : null;
        $invitationToken = $invitationToken === '' ? null : $invitationToken;

        $authResult = $this->authService->findOrCreateByEmail($email, $invitationToken);
        $user = $authResult['user'];

        // Soft-deleted account still inside its recovery window: stage a
        // pending-restore marker on the (still unauthenticated) session
        // and surface the restore prompt instead of signing the user
        // in. The client then calls restoreAccount or declineRestore -
        // same flow as the phone path.
        if ($authResult['pending_restore']) {
            Session::put(AuthService::PENDING_RESTORE_SESSION_KEY, $user->id);

            $deletedAt = $user->deleted_at ?? now();
            $expiresAt = $deletedAt->copy()->addDays(AuthService::RECOVERY_WINDOW_DAYS);
            $daysRemaining = max(0, (int) floor(now()->diffInDays($expiresAt, false)));

            return [
                'token' => null,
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

        $token = $this->authService->loginSession($user);

        return [
            'token' => $token,
            'user' => $user,
            'isNew' => $authResult['is_new'],
            'claimedOrdersCount' => $authResult['claimed']['orders'],
            'claimedMeasurementsCount' => $authResult['claimed']['measurements'],
            'pendingRestore' => null,
        ];
    }
}
