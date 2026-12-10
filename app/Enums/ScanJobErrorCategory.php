<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why an AI body-scan attempt failed
 * (`measurement_scan_jobs.error_category`). The FE renders retry copy
 * based on this - image-quality issues prompt "try a clearer photo",
 * upstream-unavailable suggests "try again in a minute", and so on.
 * Distinct from the free-form `error_message` so the FE can branch
 * without parsing strings.
 */
enum ScanJobErrorCategory: string
{
    /** Pose detection / silhouette extraction rejected the photo. */
    case ImageQuality = 'image_quality';

    /** Fitscan unreachable (connection refused, DNS failure, timeout). */
    case UpstreamUnavailable = 'upstream_unavailable';

    /** Fitscan responded with non-success (500/422). Includes pipeline crashes. */
    case UpstreamError = 'upstream_error';

    /** Claude validation specifically failed (401, rate limit, JSON parse). */
    case ClaudeFailed = 'claude_failed';

    /** Anything not covered above - keep narrow; widen the enum if a class recurs. */
    case Unknown = 'unknown';
}
