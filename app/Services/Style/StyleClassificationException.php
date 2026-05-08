<?php

declare(strict_types=1);

namespace App\Services\Style;

use RuntimeException;

/**
 * Thrown when the style classifier cannot produce a profile. The message
 * is user-friendly (no raw exception text); GraphQL surfaces it as a
 * regular error response.
 */
class StyleClassificationException extends RuntimeException {}
