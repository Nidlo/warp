<?php

declare(strict_types=1);

namespace App\Services\Security;

use RuntimeException;

/**
 * KEK provider that reads a 32-byte key from a file on disk.
 *
 * Wired via config/encryption.php when ENCRYPTION_KEK_DRIVER=file.
 * The file path is `ENCRYPTION_KEK_PATH`; the file must hold
 * exactly 32 raw bytes (no leading newlines, no base64). Generate
 * it once on the host with:
 *
 *   head -c 32 /dev/urandom > /etc/nidlo/kek.bin
 *   chmod 0400 /etc/nidlo/kek.bin
 *   chown deploy:deploy /etc/nidlo/kek.bin
 *
 * Compared to AppKeyKekProvider this gets the KEK out of the .env
 * (and therefore out of `php artisan config:show`, Sentry's auto
 * scrubbed env dumps that nonetheless sometimes leak, and the
 * env-var-style snapshot taken by config:cache). It is the
 * intermediate step before a real KMS / Vault provider lands.
 *
 * Note: this still trusts the host filesystem. A compromise of the
 * deploy user reads both APP_KEY and the KEK file. Real defence in
 * depth requires a KMS where the host never sees raw key bytes.
 */
final class FileKekProvider implements KekProvider
{
    private const KEY_LEN = SODIUM_CRYPTO_SECRETBOX_KEYBYTES; // 32

    private ?string $cached = null;

    public function __construct(
        private readonly string $path,
    ) {}

    public function key(): string
    {
        if ($this->cached !== null) {
            return $this->cached;
        }

        if ($this->path === '') {
            throw new RuntimeException('encryption: ENCRYPTION_KEK_PATH is not set for the file driver');
        }
        if (! is_file($this->path) || ! is_readable($this->path)) {
            throw new RuntimeException("encryption: KEK file at '{$this->path}' is missing or unreadable");
        }

        $bytes = file_get_contents($this->path);
        if ($bytes === false) {
            throw new RuntimeException("encryption: failed to read KEK file at '{$this->path}'");
        }
        if (strlen($bytes) !== self::KEY_LEN) {
            $actual = strlen($bytes);
            throw new RuntimeException(
                "encryption: KEK file at '{$this->path}' is {$actual} bytes; must be exactly ".self::KEY_LEN.' bytes'
            );
        }

        return $this->cached = $bytes;
    }
}
