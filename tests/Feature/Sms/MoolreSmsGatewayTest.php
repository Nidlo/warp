<?php

declare(strict_types=1);

use App\Services\Sms\MoolreSmsGateway;
use Illuminate\Support\Facades\Http;

function moolreGateway(string $vaskey = 'TEST-VASKEY', string $sender = 'Nidlo'): MoolreSmsGateway
{
    return new MoolreSmsGateway(
        vaskey: $vaskey,
        senderId: $sender,
        baseUrl: 'https://api.moolre.com',
    );
}

it('posts the documented shape to /open/sms/send and returns true on status=1', function () {
    Http::fake([
        'api.moolre.com/open/sms/send' => Http::response([
            'status' => 1,
            'code' => 'SMS01',
            'message' => 'Success',
            'data' => null,
            'go' => null,
        ], 200),
    ]);

    expect(moolreGateway()->send('+233241234567', 'hello')->success)->toBeTrue();

    Http::assertSent(function ($request) {
        $body = $request->data();

        return $request->url() === 'https://api.moolre.com/open/sms/send'
            && $request->header('X-API-VASKEY')[0] === 'TEST-VASKEY'
            && $body['type'] === 1
            && $body['senderid'] === 'Nidlo'
            && $body['messages'][0]['recipient'] === '+233241234567'
            && $body['messages'][0]['message'] === 'hello'
            && is_string($body['messages'][0]['ref'])
            && $body['messages'][0]['ref'] !== '';
    });
});

it('returns false when Moolre returns status=0 (e.g. unapproved sender ID)', function () {
    Http::fake([
        'api.moolre.com/open/sms/send' => Http::response([
            'status' => 0,
            'code' => 'ASMS07',
            'message' => 'Sender ID is not approved',
            'data' => 'senderid',
            'go' => null,
        ], 400),
    ]);

    expect(moolreGateway()->send('+233241234567', 'hi')->success)->toBeFalse();
});

it('returns false on HTTP 401 (bad VASKEY)', function () {
    Http::fake([
        'api.moolre.com/open/sms/send' => Http::response([
            'status' => 0,
            'code' => 'AUTH01',
            'message' => 'Authentication failure',
        ], 401),
    ]);

    expect(moolreGateway()->send('+233241234567', 'hi')->success)->toBeFalse();
});

it('returns false on transport exception', function () {
    Http::fake(function () {
        throw new \RuntimeException('network down');
    });

    expect(moolreGateway()->send('+233241234567', 'hi')->success)->toBeFalse();
});

it('refuses to send when credentials are missing (no HTTP call)', function () {
    Http::fake();
    Http::preventStrayRequests();

    expect(moolreGateway(vaskey: '', sender: 'Nidlo')->send('+233241234567', 'hi')->success)->toBeFalse();
    expect(moolreGateway(vaskey: 'X', sender: '')->send('+233241234567', 'hi')->success)->toBeFalse();

    Http::assertNothingSent();
});
