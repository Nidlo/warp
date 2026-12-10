<?php

declare(strict_types=1);

use App\Models\Country;
use App\Models\DesignerInvitation;
use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Auth\OtpService;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function () {
    Redis::connection()->flushdb();
    Cache::forget('active_countries');

    // Seed Ghana as active country for phone validation
    Country::create([
        'name' => 'Ghana',
        'iso2' => 'GH',
        'iso3' => 'GHA',
        'phone_code' => '233',
        'is_active' => true,
        'phone_digits' => 10,
        'phone_starts_with_zero' => true,
    ]);
});

it('requests an OTP via GraphQL', function () {
    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')->once()->andReturn(true);
    $this->app->instance(SmsService::class, $smsService);

    $response = $this->postJson('/graphql', [
        'query' => '
            mutation {
                requestOtp(phone: "+233241234567") {
                    success
                    message
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonPath('data.requestOtp.success', true);
    $response->assertJsonPath('data.requestOtp.message', 'Verification code sent.');
});

it('rejects invalid phone numbers', function () {
    $response = $this->postJson('/graphql', [
        'query' => '
            mutation {
                requestOtp(phone: "12345") {
                    success
                    message
                }
            }
        ',
    ]);

    $response->assertOk();
    expect($response->json('errors.0.message'))->toContain('valid phone number for an active country');
});

it('verifies OTP and returns auth payload with new user', function () {
    $capturedCode = null;

    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')
        ->once()
        ->withArgs(function (string $phone, string $message) use (&$capturedCode) {
            preg_match('/code is: (\d{6})/', $message, $m);
            $capturedCode = $m[1] ?? null;

            return true;
        })
        ->andReturn(true);
    $this->app->instance(SmsService::class, $smsService);

    $otpService = app(OtpService::class);
    $otpService->requestOtp('+233241234567');

    $response = $this->postJson('/graphql', [
        'query' => '
            mutation ($phone: String!, $code: String!) {
                verifyOtp(phone: $phone, code: $code) {
                    token
                    isNew
                    user {
                        id
                        phone
                    }
                }
            }
        ',
        'variables' => [
            'phone' => '+233241234567',
            'code' => (string) $capturedCode,
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    $data = $response->json('data.verifyOtp');
    expect($data['token'])->not()->toBeEmpty();
    expect($data['isNew'])->toBeTrue();
    expect($data['user']['phone'])->toBe('+233241234567');

    $this->assertDatabaseHas('users', ['phone' => '+233241234567']);
});

it('verifies OTP for existing user returns isNew false', function () {
    $capturedCode = null;

    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')
        ->once()
        ->withArgs(function (string $phone, string $message) use (&$capturedCode) {
            preg_match('/code is: (\d{6})/', $message, $m);
            $capturedCode = $m[1] ?? null;

            return true;
        })
        ->andReturn(true);
    $this->app->instance(SmsService::class, $smsService);

    User::create([
        'phone' => '+233241234567',
        'phone_verified_at' => now(),
        'is_verified' => true,
    ]);

    $otpService = app(OtpService::class);
    $otpService->requestOtp('+233241234567');

    $response = $this->postJson('/graphql', [
        'query' => '
            mutation ($phone: String!, $code: String!) {
                verifyOtp(phone: $phone, code: $code) {
                    token
                    isNew
                }
            }
        ',
        'variables' => [
            'phone' => '+233241234567',
            'code' => (string) $capturedCode,
        ],
    ]);

    $response->assertOk();
    expect($response->json('data.verifyOtp.isNew'))->toBeFalse();
});

it('verifies OTP after a wrong attempt within TTL (no resend needed)', function () {
    // SMS OTPs cost real money. Bug B: a single mistype must not invalidate
    // the still-valid code - the user should be able to retry without
    // burning a fresh SMS. This test covers the end-to-end GraphQL path.
    $capturedCode = null;

    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')
        ->once()
        ->withArgs(function (string $phone, string $message) use (&$capturedCode) {
            preg_match('/code is: (\d{6})/', $message, $m);
            $capturedCode = $m[1] ?? null;

            return true;
        })
        ->andReturn(true);
    $this->app->instance(SmsService::class, $smsService);

    $otpService = app(OtpService::class);
    $otpService->requestOtp('+233557560032');

    // Wrong attempt
    $wrong = $this->postJson('/graphql', [
        'query' => 'mutation ($phone: String!, $code: String!) {
            verifyOtp(phone: $phone, code: $code) { token isNew }
        }',
        'variables' => ['phone' => '+233557560032', 'code' => '000000'],
    ]);
    expect($wrong->json('errors.0.message'))->toContain('Invalid code');

    // Correct attempt - same TTL window, no resend
    $right = $this->postJson('/graphql', [
        'query' => 'mutation ($phone: String!, $code: String!) {
            verifyOtp(phone: $phone, code: $code) { token isNew user { id phone } }
        }',
        'variables' => ['phone' => '+233557560032', 'code' => (string) $capturedCode],
    ]);

    $right->assertOk();
    $right->assertJsonMissingPath('errors');
    expect($right->json('data.verifyOtp.user.phone'))->toBe('+233557560032');
    expect($right->json('data.verifyOtp.isNew'))->toBeTrue();
});

it('persists the session cookie so a follow-up Me query authenticates', function () {
    // Bug A reproducer: after verifyOtp, the next authed request (e.g. Me,
    // becomeDesigner, completeOnboarding) must still see the user as
    // authenticated. If the session cookie isn't sticking the user gets
    // logged out by the Apollo errorLink and bounced to /auth/phone.
    $capturedCode = null;

    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')
        ->once()
        ->withArgs(function (string $phone, string $message) use (&$capturedCode) {
            preg_match('/code is: (\d{6})/', $message, $m);
            $capturedCode = $m[1] ?? null;

            return true;
        })
        ->andReturn(true);
    $this->app->instance(SmsService::class, $smsService);

    $otpService = app(OtpService::class);
    $otpService->requestOtp('+233557560032');

    $verify = $this->postJson('/graphql', [
        'query' => 'mutation ($phone: String!, $code: String!) {
            verifyOtp(phone: $phone, code: $code) { isNew user { id } }
        }',
        'variables' => ['phone' => '+233557560032', 'code' => (string) $capturedCode],
    ]);
    $verify->assertOk();
    $verify->assertJsonMissingPath('errors');
    $userId = $verify->json('data.verifyOtp.user.id');

    // Same test client = same session - Me must return the same user
    $me = $this->postJson('/graphql', [
        'query' => '{ me { id phone isOnboarded isDesigner } }',
    ]);
    $me->assertOk();
    $me->assertJsonMissingPath('errors');
    expect($me->json('data.me.id'))->toBe($userId);
    expect($me->json('data.me.phone'))->toBe('+233557560032');
    expect($me->json('data.me.isOnboarded'))->toBeFalse();
    expect($me->json('data.me.isDesigner'))->toBeFalse();
});

it('AuthService::loginSession works when Sanctum is the active guard', function () {
    // Lighthouse's AttemptAuthentication middleware calls Auth::shouldUse()
    // with the configured `lighthouse.guards` list (sanctum, in this app).
    // That makes the AuthManager's bare default-guard return RequestGuard,
    // which has no login() method. loginSession() must explicitly target
    // the `web` SessionGuard or verifyOtp blows up at runtime with
    // "Internal server error" while passing every test that goes through
    // the controller without the same active-guard state.
    Auth::shouldUse('sanctum');

    $user = User::create([
        'phone' => '+233557560032',
        'phone_verified_at' => now(),
        'is_verified' => true,
    ]);

    $token = app(AuthService::class)->loginSession($user);

    expect($token)->not()->toBeEmpty();
    expect(Auth::guard('web')->user()?->id)->toBe($user->id);
});

it('lets a new user immediately call becomeDesigner after verifyOtp', function () {
    // Full new-designer flow: phone verify → becomeDesigner. If the session
    // cookie isn't persisted, becomeDesigner returns Unauthenticated and the
    // FE Apollo errorLink kicks the user back to /auth/phone (Bug A).
    $capturedCode = null;

    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')
        ->once()
        ->withArgs(function (string $phone, string $message) use (&$capturedCode) {
            preg_match('/code is: (\d{6})/', $message, $m);
            $capturedCode = $m[1] ?? null;

            return true;
        })
        ->andReturn(true);
    $this->app->instance(SmsService::class, $smsService);

    $otpService = app(OtpService::class);
    $otpService->requestOtp('+233557560032');

    $this->postJson('/graphql', [
        'query' => 'mutation ($phone: String!, $code: String!) {
            verifyOtp(phone: $phone, code: $code) { user { id } }
        }',
        'variables' => ['phone' => '+233557560032', 'code' => (string) $capturedCode],
    ])->assertOk();

    $code = DesignerInvitation::issue(null)['code'];
    $become = $this->postJson('/graphql', [
        'query' => 'mutation ($code: String) { becomeDesigner(inviteCode: $code) { id isDesigner designerProfile { slug } } }',
        'variables' => ['code' => $code],
    ]);
    $become->assertOk();
    $become->assertJsonMissingPath('errors');
    expect($become->json('data.becomeDesigner.id'))->not()->toBeEmpty();
    expect($become->json('data.becomeDesigner.isDesigner'))->toBeTrue();
});

it('lets an onboarded user reach Me without bouncing to login', function () {
    // Returning onboarded user - phone+OTP verify → expects clean session,
    // isOnboarded=true so the FE routes them to /dashboard.
    $capturedCode = null;

    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')
        ->once()
        ->withArgs(function (string $phone, string $message) use (&$capturedCode) {
            preg_match('/code is: (\d{6})/', $message, $m);
            $capturedCode = $m[1] ?? null;

            return true;
        })
        ->andReturn(true);
    $this->app->instance(SmsService::class, $smsService);

    User::create([
        'phone' => '+233557560032',
        'phone_verified_at' => now(),
        'is_verified' => true,
        'first_name' => 'Test',
        'onboarded_at' => now(),
    ]);

    $otpService = app(OtpService::class);
    $otpService->requestOtp('+233557560032');

    $this->postJson('/graphql', [
        'query' => 'mutation ($phone: String!, $code: String!) {
            verifyOtp(phone: $phone, code: $code) { isNew user { isOnboarded } }
        }',
        'variables' => ['phone' => '+233557560032', 'code' => (string) $capturedCode],
    ])->assertJsonPath('data.verifyOtp.user.isOnboarded', true);

    $me = $this->postJson('/graphql', [
        'query' => '{ me { id isOnboarded } }',
    ]);
    expect($me->json('data.me.isOnboarded'))->toBeTrue();
});

it('rejects wrong OTP code', function () {
    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')->once()->andReturn(true);
    $this->app->instance(SmsService::class, $smsService);

    $otpService = app(OtpService::class);
    $otpService->requestOtp('+233241234567');

    $response = $this->postJson('/graphql', [
        'query' => '
            mutation {
                verifyOtp(phone: "+233241234567", code: "000000") {
                    token
                    isNew
                }
            }
        ',
    ]);

    $response->assertOk();
    expect($response->json('errors.0.message'))->toContain('Invalid code');
});

it('allows an invited user to become a designer', function () {
    $user = User::create([
        'phone' => '+233241234567',
        'is_verified' => true,
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'variables' => ['code' => DesignerInvitation::issue(null)['code']],
        'query' => '
            mutation ($code: String) {
                becomeDesigner(inviteCode: $code) {
                    id
                    isDesigner
                    designerProfile {
                        id
                        isAcceptingOrders
                    }
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.becomeDesigner.isDesigner'))->toBeTrue();
    expect($response->json('data.becomeDesigner.designerProfile'))->not()->toBeNull();
    $this->assertDatabaseHas('designer_profiles', ['user_id' => $user->id]);
});

it('becomeDesigner is idempotent', function () {
    $user = User::factory()->designer()->create();
    \App\Models\DesignerProfile::factory()->create(['user_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation {
                becomeDesigner {
                    id
                    isDesigner
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.becomeDesigner.isDesigner'))->toBeTrue();
    // Still only one designer profile
    expect($user->refresh()->designerProfile)->not()->toBeNull();
});

it('completes onboarding for user', function () {
    $user = User::create([
        'phone' => '+233241234567',
        'is_verified' => true,
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation {
                completeOnboarding {
                    id
                    isOnboarded
                    onboardedAt
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.completeOnboarding.isOnboarded'))->toBeTrue();
    expect($response->json('data.completeOnboarding.onboardedAt'))->not()->toBeNull();
});

it('returns current user via me query', function () {
    $user = User::create([
        'phone' => '+233241234567',
        'first_name' => 'Kofi',
        'last_name' => 'Mensah',
        'is_verified' => true,
        'onboarded_at' => now(),
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            query {
                me {
                    id
                    firstName
                    lastName
                    fullName
                    phone
                    isVerified
                    isDesigner
                    isOnboarded
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.me.firstName'))->toBe('Kofi');
    expect($response->json('data.me.lastName'))->toBe('Mensah');
    expect($response->json('data.me.fullName'))->toBe('Kofi Mensah');
    expect($response->json('data.me.phone'))->toBe('+233241234567');
    expect($response->json('data.me.isDesigner'))->toBeFalse();
    expect($response->json('data.me.isOnboarded'))->toBeTrue();
});

it('rejects me query without authentication', function () {
    $response = $this->postJson('/graphql', [
        'query' => '
            query {
                me {
                    id
                }
            }
        ',
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not()->toBeEmpty();
});

it('logs out and revokes all tokens', function () {
    $user = User::create([
        'phone' => '+233241234567',
        'is_verified' => true,
    ]);

    $user->createToken('test-device');
    expect($user->tokens()->count())->toBe(1);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation {
                logout
            }
        ',
    ]);

    $response->assertOk();
    expect($response->json('data.logout'))->toBeTrue();
    expect($user->tokens()->count())->toBe(0);
});

it('signs out of all devices - revokes every token and deletes every session row', function () {
    $user = User::create([
        'phone' => '+233241234568',
        'is_verified' => true,
    ]);

    // Simulate three logged-in devices: three Sanctum tokens + three session rows.
    $user->createToken('phone');
    $user->createToken('tablet');
    $user->createToken('laptop');
    expect($user->tokens()->count())->toBe(3);

    \DB::table('sessions')->insert([
        ['id' => 'sess-phone', 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp],
        ['id' => 'sess-tablet', 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp],
        ['id' => 'sess-laptop', 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp],
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation {
                signOutAllDevices
            }
        ',
    ]);

    $response->assertOk();
    expect($response->json('data.signOutAllDevices'))->toBeTrue();
    expect($user->tokens()->count())->toBe(0);
    expect(\DB::table('sessions')->where('user_id', $user->id)->count())->toBe(0);
});

it('signOutAllDevices does not affect other users sessions', function () {
    $alice = User::create(['phone' => '+233241000001', 'is_verified' => true]);
    $bob = User::create(['phone' => '+233241000002', 'is_verified' => true]);

    \DB::table('sessions')->insert([
        ['id' => 'sess-alice', 'user_id' => $alice->id, 'payload' => '', 'last_activity' => now()->timestamp],
        ['id' => 'sess-bob', 'user_id' => $bob->id, 'payload' => '', 'last_activity' => now()->timestamp],
    ]);

    $response = $this->actingAs($alice, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation { signOutAllDevices }',
    ]);

    $response->assertOk();
    expect(\DB::table('sessions')->where('user_id', $alice->id)->count())->toBe(0);
    // Bob's session is intact.
    expect(\DB::table('sessions')->where('user_id', $bob->id)->count())->toBe(1);
});

// ─── T&C version capture (BE-NIDLO-AUTH-03 + AUTH-20) ────────────────────────

it('stamps the current terms version on phone-OTP signup', function () {
    config()->set('legal.terms_version', '2026-05-03');

    $authService = app(\App\Services\Auth\AuthService::class);
    $result = $authService->findOrCreateByPhone('+233241234599');

    expect($result['is_new'])->toBeTrue();
    expect($result['user']->terms_accepted_version)->toBe('2026-05-03');
    expect($result['user']->terms_accepted_at)->not()->toBeNull();
});

it('does NOT reset terms_accepted_version on returning phone login', function () {
    config()->set('legal.terms_version', '2099-01-01');

    User::create([
        'phone' => '+233241234600',
        'is_verified' => true,
        'terms_accepted_at' => now()->subYear(),
        'terms_accepted_version' => '2024-01-01',
    ]);

    $authService = app(\App\Services\Auth\AuthService::class);
    $result = $authService->findOrCreateByPhone('+233241234600');

    expect($result['is_new'])->toBeFalse();
    // Existing acceptance stays - the FE is responsible for prompting re-accept.
    expect($result['user']->terms_accepted_version)->toBe('2024-01-01');
});

it('stamps the current terms version on social signup', function () {
    config()->set('legal.terms_version', '2026-05-03');

    $authService = app(\App\Services\Auth\AuthService::class);
    $result = $authService->findOrCreateBySocialProvider(
        provider: 'google',
        providerId: 'google-sub-12345',
        email: 'newuser@example.com',
        firstName: 'Ama',
        lastName: 'Owusu',
    );

    expect($result['is_new'])->toBeTrue();
    expect($result['user']->terms_accepted_version)->toBe('2026-05-03');
    expect($result['user']->terms_accepted_at)->not()->toBeNull();
});

// ─── Invitation token capture (BE-NIDLO-AUTH-21) ────────────────────────

it('stamps invitation_token on phone signup when supplied', function () {
    $token = 'INVITE-2026-COHORT-A';
    $service = app(\App\Services\Auth\AuthService::class);
    $result = $service->findOrCreateByPhone('+233241234600', $token);

    expect($result['is_new'])->toBeTrue();
    expect($result['user']->invitation_token)->toBe($token);
});

it('does NOT overwrite invitation_token on a returning phone login', function () {
    User::create([
        'phone' => '+233241234601',
        'is_verified' => true,
        'invitation_token' => 'ORIGINAL-INVITE',
    ]);

    $service = app(\App\Services\Auth\AuthService::class);
    $result = $service->findOrCreateByPhone('+233241234601', 'NEW-INVITE');

    expect($result['is_new'])->toBeFalse();
    // Invites are first-tap only; a returning user keeps the original.
    expect($result['user']->invitation_token)->toBe('ORIGINAL-INVITE');
});

it('stamps invitation_token on social signup when supplied', function () {
    $service = app(\App\Services\Auth\AuthService::class);
    $result = $service->findOrCreateBySocialProvider(
        provider: 'google',
        providerId: 'google-sub-invite-1',
        email: 'invitee@example.com',
        firstName: 'Ama',
        lastName: 'Owusu',
        invitationToken: 'INVITE-DESIGNER-COHORT',
    );

    expect($result['is_new'])->toBeTrue();
    expect($result['user']->invitation_token)->toBe('INVITE-DESIGNER-COHORT');
});

it('null invitationToken on signup leaves the column null', function () {
    $service = app(\App\Services\Auth\AuthService::class);
    $result = $service->findOrCreateByPhone('+233241234602');

    expect($result['user']->invitation_token)->toBeNull();
});

it('completeOnboarding re-stamps the current terms version', function () {
    config()->set('legal.terms_version', '2026-06-01');

    // User signed up months ago on a stale T&C version.
    $user = User::create([
        'phone' => '+233241234601',
        'is_verified' => true,
        'terms_accepted_at' => now()->subMonths(2),
        'terms_accepted_version' => '2026-03-15',
    ]);

    $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation { completeOnboarding { id isOnboarded } }',
    ])->assertOk()->assertJsonMissingPath('errors');

    $user->refresh();
    expect($user->terms_accepted_version)->toBe('2026-06-01');
    expect($user->onboarded_at)->not()->toBeNull();
});
