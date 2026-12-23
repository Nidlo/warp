<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Telegram\TelegramUpdateHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Receives Telegram bot updates. The shared secret header is checked before
 * the body is read; each update id is handled once. Verified calls always get
 * 200 so Telegram never redelivers an update that was already handled.
 */
class TelegramWebhookController extends Controller
{
    private const DEDUPE_HOURS = 24;

    public function __construct(private readonly TelegramUpdateHandler $handler) {}

    public function __invoke(Request $request): JsonResponse
    {
        $secret = (string) config('messaging.telegram.webhook_secret');
        $given = $request->header('X-Telegram-Bot-Api-Secret-Token');

        if ($secret === '' || ! is_string($given) || ! hash_equals($secret, $given)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $update = $request->json()->all();
        $updateId = $update['update_id'] ?? null;

        if (! is_int($updateId) || ! Cache::add("telegram:update:{$updateId}", true, now()->addHours(self::DEDUPE_HOURS))) {
            return response()->json(['ok' => true]);
        }

        try {
            $this->handler->handle($update);
        } catch (Throwable $e) {
            report($e);
        }

        return response()->json(['ok' => true]);
    }
}
