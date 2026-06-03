<?php

declare(strict_types=1);

namespace App\Services\Security;

use RuntimeException;

/**
 * Default KEK provider for Inc 1A/1B.
 *
 * Derives the 32-byte KEK as sha256(APP_KEY). Same algorithm the
 * previous in-service implementation used; this class just isolates
 * the call site so config/encryption.php can swap to a KMS or Vault
 * provider in Inc 1C without touching the service or any row data.
 */
final class AppKeyKekProvider implements KekProvider
{
    public function __construct(
        private readonly string $appKey,
    ) {}

    public function key(): string
    {
        if ($this->appKey === '') {
            throw new RuntimeException('encryption: APP_KEY is not set');
        }

        $key = $this->appKey;
        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);
            if ($decoded === false) {
                throw new RuntimeException('encryption: APP_KEY is not valid base64');
            }
            $key = $decoded;
        }

        return hash('sha256', $key, true);
    }
}
