<?php

declare(strict_types=1);

namespace App\Http\Controllers\Testing;

use App\Http\Controllers\Controller;
use App\Http\Controllers\TelegramWebhookController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * E2e helpers: feed a provider payload to the real webhook controller with
 * the shared secret added, as the provider would send it. Reachable only when
 * APP_ENV is testing.
 */
class TestingWebhookController extends Controller
{
    public function telegram(Request $request, TelegramWebhookController $webhook): JsonResponse
    {
        $request->headers->set('X-Telegram-Bot-Api-Secret-Token', (string) config('messaging.telegram.webhook_secret'));

        return $webhook($request);
    }
}
