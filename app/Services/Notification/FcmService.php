<?php

declare(strict_types=1);

namespace App\Services\Notification;

use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\MessagingException;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification;

class FcmService
{
    public function __construct(
        private readonly ?Messaging $messaging = null,
    ) {}

    public function isConfigured(): bool
    {
        return $this->messaging !== null;
    }

    /**
     * Send a push notification via Firebase Cloud Messaging.
     *
     * Returns true on success, false on failure. Never throws.
     */
    public function send(string $fcmToken, string $title, string $body, array $data = []): bool
    {
        if ($this->messaging === null) {
            Log::debug('FCM not configured - skipping push notification');

            return false;
        }

        try {
            // CloudMessage SDK API: build a fresh message via `new()` and
            // bind the device token via `toToken()`. The previous
            // `CloudMessage::withTarget('token', $token)` form is from an
            // older SDK and silently 500s in production. (BE-NIDLO-PUSH-07)
            $message = CloudMessage::new()
                ->toToken($fcmToken)
                ->withNotification(Notification::create($title, $body))
                ->withData(array_map(strval(...), $data));

            $this->messaging->send($message);

            return true;
        } catch (MessagingException $e) {
            // Invalid/expired token - clear it so we don't keep retrying
            if ($this->isInvalidTokenError($e)) {
                $this->clearInvalidToken($fcmToken);
            }

            Log::warning('FCM push failed', [
                'error' => $e->getMessage(),
            ]);

            return false;
        } catch (\Throwable $e) {
            Log::warning('FCM push failed (unexpected)', [
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    private function isInvalidTokenError(MessagingException $e): bool
    {
        $message = strtolower($e->getMessage());

        return str_contains($message, 'not-registered')
            || str_contains($message, 'invalid-registration-token')
            || str_contains($message, 'invalid-argument');
    }

    private function clearInvalidToken(string $fcmToken): void
    {
        \App\Models\User::where('fcm_token', $fcmToken)
            ->update(['fcm_token' => null]);

        Log::info('Cleared invalid FCM token', [
            'token_prefix' => substr($fcmToken, 0, 10).'...',
        ]);
    }
}
