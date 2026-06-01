<?php

declare(strict_types=1);

namespace App\Services\Notification;

use Illuminate\Support\Facades\Log;
use Resend;
use Resend\Exceptions\ErrorException;
use Throwable;

/**
 * BE-NIDLO-NOTIF-08 - Thin wrapper over the Resend SDK. Sits below
 * NotificationService::send() so the channel router (push / sms /
 * email) stays one level of indirection thick.
 *
 * No-op when `RESEND_API_KEY` is empty. Lets dev / CI run the full
 * notification path with the in-app row + push + sms paths firing
 * normally and the email path safely logging "skipped: no key".
 *
 * NOT a Laravel Mailable. We deliberately bypass `Mail::to(...)->send`
 * because NotificationService already routes channels - adding the
 * Mail facade layer would just double-wrap our own dispatch. Direct
 * Resend client + Blade->render is one less abstraction.
 */
class ResendMailer
{
    /**
     * Send a single transactional email. Returns the Resend message id
     * on success, null on no-op or failure (callers don't branch on
     * the id; any failure is logged here).
     *
     * @param  string  $toAddress  Recipient.
     * @param  string  $subject  Subject line.
     * @param  string  $html  Fully-rendered HTML body.
     * @param  string|null  $unsubscribeUrl  Adds `List-Unsubscribe` header so
     *                                       Gmail / Outlook show a one-click
     *                                       unsubscribe button (RFC 8058).
     */
    public function send(
        string $toAddress,
        string $subject,
        string $html,
        ?string $unsubscribeUrl = null,
    ): ?string {
        $apiKey = (string) config('services.resend.key', '');
        if ($apiKey === '') {
            // Dev-time path: no key configured. We log and bail so a fresh
            // checkout can run the notification pipeline end-to-end with
            // only push + sms wired. Production deploys MUST set the key.
            Log::info('ResendMailer skipped: no RESEND_API_KEY configured', [
                'to' => $toAddress,
                'subject' => $subject,
            ]);

            return null;
        }

        $from = sprintf(
            '%s <%s>',
            (string) config('services.resend.from_name', 'Nidlo'),
            (string) config('services.resend.from_address', 'noreply@nidlo.test'),
        );

        $headers = [];
        if ($unsubscribeUrl !== null && $unsubscribeUrl !== '') {
            // RFC 8058 one-click unsubscribe. Mail clients render a button
            // that fires a POST to the URL; we accept GET too on the route.
            $headers['List-Unsubscribe'] = "<{$unsubscribeUrl}>";
            $headers['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
        }

        try {
            $client = Resend::client($apiKey);
            $response = $client->emails->send([
                'from' => $from,
                'to' => [$toAddress],
                'subject' => $subject,
                'html' => $html,
                'headers' => $headers,
            ]);

            // Resend\Email uses magic property access, so `property_exists`
            // returns false even when `->id` is populated. We were silently
            // reporting failure on every successful send. Use the magic
            // accessor directly + null-coalesce so a real id surfaces and
            // an unexpected response shape still null-returns cleanly.
            if (! is_object($response)) {
                return null;
            }
            /** @var mixed $id */
            $id = $response->id ?? null;

            return is_string($id) || is_int($id) ? (string) $id : null;
        } catch (ErrorException|Throwable $e) {
            // S-13 - log the technical detail, never let it bubble to a
            // user-facing surface. Notification dispatch is fire-and-forget;
            // a failed email shouldn't kill the in-app row.
            Log::warning('ResendMailer send failed', [
                'to' => $toAddress,
                'subject' => $subject,
                'exception' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
