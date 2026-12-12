<?php

declare(strict_types=1);

namespace App\Services\Mail;

/**
 * A transactional email provider. Every send is mirrored to the
 * outbound-message log by the implementation.
 */
interface MailChannel
{
    /**
     * Send one rendered email. Returns the provider's message id, or null
     * when the send failed or was skipped because no key is configured.
     *
     * @param  string|null  $unsubscribeUrl  Adds RFC 8058 List-Unsubscribe headers.
     * @param  string|null  $category  Log category; `otp` bodies are redacted in the log.
     */
    public function send(
        string $toAddress,
        string $subject,
        string $html,
        ?string $unsubscribeUrl = null,
        ?string $category = null,
        ?string $userId = null,
    ): ?string;

    /**
     * Whether an API key is set. Without one, sends are logged and skipped.
     */
    public function isConfigured(): bool;
}
