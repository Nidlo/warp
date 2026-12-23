<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Whatsapp\WhatsappWebhookHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * Meta's WhatsApp webhook. The subscription check echoes the challenge only
 * for the configured verify token; every POST must carry a valid
 * X-Hub-Signature-256 over the raw body before anything is decoded.
 */
class WhatsappWebhookController extends Controller
{
    public function __construct(private readonly WhatsappWebhookHandler $handler) {}

    public function verify(Request $request): Response
    {
        $token = (string) config('messaging.whatsapp.verify_token');
        $given = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');

        if (
            $token === ''
            || $request->query('hub_mode') !== 'subscribe'
            || ! is_string($given) || ! hash_equals($token, $given)
            || ! is_string($challenge) || preg_match('/^[A-Za-z0-9_-]{1,128}$/', $challenge) !== 1
        ) {
            return response('Forbidden', 403, ['Content-Type' => 'text/plain']);
        }

        return response($challenge, 200, ['Content-Type' => 'text/plain']);
    }

    public function receive(Request $request): JsonResponse
    {
        $secret = (string) config('messaging.whatsapp.app_secret');
        $signature = $request->header('X-Hub-Signature-256');

        if (
            $secret === ''
            || ! is_string($signature)
            || ! hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), $signature)
        ) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        try {
            $this->handler->handle((array) json_decode($request->getContent(), true));
        } catch (Throwable $e) {
            report($e);
        }

        return response()->json(['ok' => true]);
    }
}
