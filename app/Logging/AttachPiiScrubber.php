<?php

declare(strict_types=1);

namespace App\Logging;

use Illuminate\Log\Logger;

/**
 * Channel tap that attaches the PiiLogProcessor to a Monolog logger.
 *
 * Referenced from config/logging.php as the `tap` value on every
 * channel that should scrub PII before writing. Single source of
 * truth for the PII list comes from PiiScrubber::PII_KEYS.
 */
final class AttachPiiScrubber
{
    public function __invoke(Logger $logger): void
    {
        $logger->pushProcessor(new PiiLogProcessor);
    }
}
