<?php

declare(strict_types=1);

namespace App\Http\Controllers\Testing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Testing\TestingLoginRequest;
use App\Models\DesignerInvitation;
use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Auth\PhoneValidationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

/**
 * E2e helpers: sign a browser in without a code, hand out designer invite
 * codes, and reset rate-limit counters between runs. Reachable only when
 * APP_ENV is testing.
 */
class TestingAuthController extends Controller
{
    public function __construct(private readonly AuthService $authService) {}

    /**
     * Find or create a user with a verified email (or, given a phone, a
     * phone-only account from before email sign-in), optionally as an onboarded
     * client or designer, and start a session for them. Returns what the PWA
     * needs to seed its signed-in state.
     */
    public function login(TestingLoginRequest $request): JsonResponse
    {
        $phone = $request->validated('phone');

        /** @var User $user */
        $user = $phone !== null
            ? User::query()->firstOrCreate(
                ['phone' => PhoneValidationService::normalize($phone)],
                ['phone_verified_at' => now(), 'is_verified' => true],
            )
            : $this->authService->findOrCreateByEmail($request->validated('email'))['user'];

        if ($request->validated('role') === 'designer' && ! $user->isDesigner()) {
            $this->authService->becomeDesigner($user, DesignerInvitation::issue(null, 'e2e')['code']);
        }

        if ($request->boolean('onboarded')) {
            $this->authService->completeOnboarding($user);
        }

        $this->authService->loginSession($user);

        return response()->json([
            'id' => $user->id,
            'email' => $user->email,
            'phone' => $user->phone,
            'emailVerifiedAt' => $user->email_verified_at?->toIso8601String(),
            'isDesigner' => $user->isDesigner(),
            'isOnboarded' => $user->onboarded_at !== null,
        ]);
    }

    /**
     * Issue a one-time designer invite code for an e2e signup.
     */
    public function designerInvite(): JsonResponse
    {
        return response()->json(['code' => DesignerInvitation::issue(null, 'e2e')['code']]);
    }

    /**
     * Empty the cache store, so rate-limit counters from an earlier run
     * don't refuse this one.
     */
    public function reset(): Response
    {
        Cache::flush();

        return response()->noContent();
    }
}
