<?php

declare(strict_types=1);

namespace App\Casts;

use App\Services\Security\EnvelopeEncryptionService;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Eloquent cast that envelope-encrypts a single column under a named
 * scope. The scope (and an optional 'array' mode for JSON columns)
 * is passed as cast arguments:
 *
 *   protected function casts(): array
 *   {
 *       return [
 *           'data_mm' => EnvelopeEncrypted::class.':measurements,array',
 *       ];
 *   }
 *
 * During the backfill window, a legacy plaintext row (one that does
 * not start with the "v{N}:" envelope prefix) is returned verbatim
 * (decoded as JSON when mode=array). The next write through the cast
 * stores it as ciphertext, so the backfill is effectively the next
 * touch on every row.
 */
class EnvelopeEncrypted implements CastsAttributes
{
    public function __construct(
        private readonly string $scope,
        private readonly string $mode = 'string',
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value === null) {
            return null;
        }

        $raw = (string) $value;
        $svc = app(EnvelopeEncryptionService::class);

        if (! $svc->looksLikeEnvelope($raw)) {
            // Legacy plaintext from the pre-encryption era. Return as
            // is so the application can keep functioning while the
            // backfill / next-touch path migrates each row.
            return $this->mode === 'array' ? json_decode($raw, true) : $raw;
        }

        $plaintext = $svc->decrypt($this->scope, $raw);

        return $this->mode === 'array' ? json_decode($plaintext, true) : $plaintext;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        if ($value === null) {
            return [$key => null];
        }

        $plaintext = $this->mode === 'array'
            ? (string) json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
            : (string) $value;

        return [$key => app(EnvelopeEncryptionService::class)->encrypt($this->scope, $plaintext)];
    }
}
