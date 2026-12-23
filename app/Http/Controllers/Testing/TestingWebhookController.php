<?php

declare(strict_types=1);

namespace App\Http\Controllers\Testing;

use App\Http\Controllers\Controller;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Controllers\WhatsappWebhookController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * E2e helpers: feed a provider payload to the real webhook controller with
 * the shared secret or signature added, as the provider would send it.
 * The bot's replies are answered locally, so e2e runs never reach the
 * provider. Reachable only when APP_ENV is testing.
 */
class TestingWebhookController extends Controller
{
    public function telegram(Request $request, TelegramWebhookController $webhook): JsonResponse
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        $request->headers->set('X-Telegram-Bot-Api-Secret-Token', (string) config('messaging.telegram.webhook_secret'));

        return $webhook($request);
    }

    public function whatsapp(Request $request, WhatsappWebhookController $webhook): JsonResponse
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.e2e']]])]);
        $signature = hash_hmac('sha256', $request->getContent(), (string) config('messaging.whatsapp.app_secret'));
        $request->headers->set('X-Hub-Signature-256', 'sha256='.$signature);

        return $webhook->receive($request);
    }
}
