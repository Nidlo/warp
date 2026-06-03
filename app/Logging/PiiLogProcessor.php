<?php

declare(strict_types=1);

namespace App\Logging;

use App\Sentry\PiiScrubber;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Monolog processor that strips the same PII keys PiiScrubber masks
 * for Sentry, but from structured log payloads (Log::info, Log::error,
 * channel-specific contexts).
 *
 * Wired via the `tap` hook in config/logging.php so every channel that
 * opts in passes records through here before they hit disk / Papertrail
 * / wherever. A `Log::info('payment processed', ['metadata' => ...])`
 * call no longer ships the raw Paystack response into the log file.
 *
 * Key list is reused from PiiScrubber so the two scrubbers can never
 * drift: one source of truth for "what counts as PII at this codebase".
 */
final class PiiLogProcessor implements ProcessorInterface
{
    private const REDACTED = '[redacted]';

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(context: $this->scrub($record->context));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function scrub(array $data): array
    {
        foreach ($data as $key => $value) {
            if ($this->isPiiKey((string) $key)) {
                $data[$key] = self::REDACTED;

                continue;
            }
            if (is_array($value)) {
                $data[$key] = $this->scrub($value);
            }
        }

        return $data;
    }

    private function isPiiKey(string $key): bool
    {
        $lower = strtolower($key);
        foreach (PiiScrubber::PII_KEYS as $needle) {
            if ($lower === $needle) {
                return true;
            }
        }

        return false;
    }
}
