<?php

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(Tests\TestCase::class)
 // ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * The real notification service with its senders swapped for the given
 * mocks; any sender not given is a mock that ignores every call.
 */
function notificationService(
    ?App\Services\Sms\SmsService $sms = null,
    ?App\Services\Notification\ResendMailer $mailer = null,
    ?App\Services\Notification\FcmService $fcm = null,
): App\Services\Notification\NotificationService {
    app()->instance(App\Services\Sms\SmsService::class, $sms ?? Mockery::mock(App\Services\Sms\SmsService::class)->shouldIgnoreMissing());
    app()->instance(App\Services\Notification\ResendMailer::class, $mailer ?? Mockery::mock(App\Services\Notification\ResendMailer::class)->shouldIgnoreMissing());
    app()->instance(App\Services\Notification\FcmService::class, $fcm ?? Mockery::mock(App\Services\Notification\FcmService::class)->shouldIgnoreMissing());

    return app(App\Services\Notification\NotificationService::class);
}

/**
 * A configured FCM mock that records every push it is asked to send.
 *
 * @param  array<int, array{token: string, title: string, body: string, data: array<string, mixed>}>  $sent
 */
function recordingFcm(array &$sent, bool $succeeds = true): App\Services\Notification\FcmService
{
    $fcm = Mockery::mock(App\Services\Notification\FcmService::class);
    $fcm->allows('isConfigured')->andReturn(true);
    $fcm->allows('send')->andReturnUsing(function (string $token, string $title, string $body, array $data = []) use (&$sent, $succeeds): bool {
        $sent[] = compact('token', 'title', 'body', 'data');

        return $succeeds;
    });

    return $fcm;
}
