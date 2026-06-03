<?php

declare(strict_types=1);

namespace App\Services\Security;

/**
 * Single-method contract for sourcing the Key Encryption Key.
 *
 * The encryption module never touches APP_KEY (or any future KMS /
 * Vault endpoint) directly - it asks an implementation of this
 * interface for 32 raw bytes. Swapping providers is one config
 * change in config/encryption.php; no migration, no key rewrap.
 *
 * Provider implementations MUST return exactly 32 bytes (the
 * libsodium secretbox key length) on every call. Caller is allowed
 * to assume the value is stable across calls in the same request.
 */
interface KekProvider
{
    /** @return string raw 32-byte key */
    public function key(): string;
}
