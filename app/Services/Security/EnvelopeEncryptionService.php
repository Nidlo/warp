<?php

declare(strict_types=1);

namespace App\Services\Security;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Envelope encryption with libsodium secretbox.
 *
 * Data is encrypted with a per-scope DEK (Data Encryption Key) that is
 * itself wrapped under the KEK (Key Encryption Key) derived from APP_KEY.
 *
 * Wire format for both row ciphertext and wrapped DEKs:
 *
 *   base64( nonce[24] || ciphertext )
 *
 * Row ciphertext is additionally prefixed with the DEK version so a
 * rotated scope can still decrypt older rows:
 *
 *   "v{N}:" base64( nonce[24] || ciphertext )
 *
 * The KEK source is intentionally a single method so swapping to KMS /
 * Vault later is one call site, not a rewrite. See docs/security/encryption.md
 * for the migration path.
 */
class EnvelopeEncryptionService
{
    private const NONCE_LEN = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES; // 24

    private const KEY_LEN = SODIUM_CRYPTO_SECRETBOX_KEYBYTES;      // 32

    /** @var array<string, array<int, string>> scope => version => DEK */
    private array $dekCache = [];

    /** @var array<string, int> scope => current version */
    private array $currentVersionCache = [];

    public function encrypt(string $scope, string $plaintext): string
    {
        [$version, $dek] = $this->currentDek($scope);
        $nonce = random_bytes(self::NONCE_LEN);
        $ciphertext = sodium_crypto_secretbox($plaintext, $nonce, $dek);

        return 'v'.$version.':'.base64_encode($nonce.$ciphertext);
    }

    public function decrypt(string $scope, string $envelope): string
    {
        [$version, $payload] = $this->parseEnvelope($envelope);
        $dek = $this->dekForVersion($scope, $version);

        $raw = base64_decode($payload, true);
        if ($raw === false || strlen($raw) < self::NONCE_LEN + 1) {
            throw new RuntimeException('envelope: malformed payload');
        }
        $nonce = substr($raw, 0, self::NONCE_LEN);
        $ciphertext = substr($raw, self::NONCE_LEN);

        $plaintext = sodium_crypto_secretbox_open($ciphertext, $nonce, $dek);
        if ($plaintext === false) {
            // Authentication tag failed - tampered, wrong DEK, or
            // wrong KEK. Never leak which.
            throw new RuntimeException('envelope: decrypt failed');
        }

        return $plaintext;
    }

    /**
     * Heuristic check: does this string look like our envelope format?
     * Used by the Eloquent cast to identify legacy-plaintext rows
     * during the backfill window.
     */
    public function looksLikeEnvelope(string $value): bool
    {
        return preg_match('/^v\d+:[A-Za-z0-9+\/=]+$/', $value) === 1;
    }

    /**
     * Idempotent: insert a v1 DEK for the scope if none exists.
     * Called from the seeding migration and the artisan rotate command.
     */
    public function createInitialDek(string $scope): void
    {
        $exists = DB::table('data_encryption_keys')
            ->where('scope', $scope)
            ->exists();
        if ($exists) {
            return;
        }

        $dek = random_bytes(self::KEY_LEN);
        DB::table('data_encryption_keys')->insert([
            'id' => Str::uuid()->toString(),
            'scope' => $scope,
            'version' => 1,
            'wrapped_dek' => $this->wrapDek($dek),
            'retired_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @return array{0:int, 1:string} [version, dek]
     */
    private function currentDek(string $scope): array
    {
        $version = $this->currentVersionCache[$scope] ?? null;
        if ($version === null) {
            $row = DB::table('data_encryption_keys')
                ->where('scope', $scope)
                ->whereNull('retired_at')
                ->orderByDesc('version')
                ->first();
            if ($row === null) {
                throw new RuntimeException("envelope: no active DEK for scope '{$scope}'");
            }
            $version = (int) $row->version;
            $this->currentVersionCache[$scope] = $version;
            $this->dekCache[$scope][$version] = $this->unwrapDek((string) $row->wrapped_dek);
        }

        return [$version, $this->dekCache[$scope][$version]];
    }

    private function dekForVersion(string $scope, int $version): string
    {
        if (isset($this->dekCache[$scope][$version])) {
            return $this->dekCache[$scope][$version];
        }

        $row = DB::table('data_encryption_keys')
            ->where('scope', $scope)
            ->where('version', $version)
            ->first();
        if ($row === null) {
            throw new RuntimeException("envelope: no DEK v{$version} for scope '{$scope}'");
        }

        return $this->dekCache[$scope][$version] = $this->unwrapDek((string) $row->wrapped_dek);
    }

    /**
     * @return array{0:int, 1:string} [version, base64-payload]
     */
    private function parseEnvelope(string $envelope): array
    {
        if (! preg_match('/^v(\d+):([A-Za-z0-9+\/=]+)$/', $envelope, $m)) {
            throw new RuntimeException('envelope: missing version prefix');
        }

        return [(int) $m[1], $m[2]];
    }

    private function wrapDek(string $dek): string
    {
        $kek = $this->kek();
        $nonce = random_bytes(self::NONCE_LEN);
        $ciphertext = sodium_crypto_secretbox($dek, $nonce, $kek);

        return base64_encode($nonce.$ciphertext);
    }

    private function unwrapDek(string $wrapped): string
    {
        $kek = $this->kek();
        $raw = base64_decode($wrapped, true);
        if ($raw === false || strlen($raw) < self::NONCE_LEN + 1) {
            throw new RuntimeException('envelope: malformed wrapped DEK');
        }
        $nonce = substr($raw, 0, self::NONCE_LEN);
        $ciphertext = substr($raw, self::NONCE_LEN);

        $dek = sodium_crypto_secretbox_open($ciphertext, $nonce, $kek);
        if ($dek === false) {
            throw new RuntimeException('envelope: KEK unwrap failed');
        }

        return $dek;
    }

    /**
     * Today the KEK is sha256(APP_KEY). When this swaps to KMS / Vault,
     * the new implementation goes in this method and nothing else in
     * the codebase changes. The mid-transition runbook will rotate
     * every wrapped_dek through unwrap-with-old-KEK then
     * wrap-with-new-KEK without re-encrypting row data.
     */
    private function kek(): string
    {
        $appKey = (string) config('app.key');
        if ($appKey === '') {
            throw new RuntimeException('envelope: APP_KEY is not set');
        }
        if (str_starts_with($appKey, 'base64:')) {
            $decoded = base64_decode(substr($appKey, 7), true);
            if ($decoded === false) {
                throw new RuntimeException('envelope: APP_KEY is not valid base64');
            }
            $appKey = $decoded;
        }

        return hash('sha256', $appKey, true);
    }
}
