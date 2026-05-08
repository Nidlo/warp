<?php

declare(strict_types=1);

use App\Jobs\SendPushNotification;
use App\Services\Notification\FcmService;

it('forwards token, title, body, and data to FcmService::send', function () {
    $fcm = Mockery::mock(FcmService::class);
    $fcm->shouldReceive('send')
        ->once()
        ->with('fake-token', 'Hello', 'Body text', ['order_id' => 'abc-123'])
        ->andReturn(true);

    $job = new SendPushNotification(
        fcmToken: 'fake-token',
        title: 'Hello',
        body: 'Body text',
        data: ['order_id' => 'abc-123'],
    );

    $job->handle($fcm);
});

it('swallows FcmService failures without throwing', function () {
    $fcm = Mockery::mock(FcmService::class);
    // FcmService::send returns false on transient failure but never throws;
    // the job's contract is the same — fire-and-forget with no retry.
    $fcm->shouldReceive('send')->once()->andReturn(false);

    $job = new SendPushNotification(
        fcmToken: 'fake-token',
        title: 'Hello',
        body: 'Body text',
    );

    expect(fn () => $job->handle($fcm))->not->toThrow(Throwable::class);
});

it('implements ShouldQueue so dispatch lands on the queue', function () {
    $job = new SendPushNotification(
        fcmToken: 'fake-token',
        title: 'Hello',
        body: 'Body text',
    );

    expect($job)->toBeInstanceOf(\Illuminate\Contracts\Queue\ShouldQueue::class);
});
