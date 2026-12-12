<?php

declare(strict_types=1);

namespace App\GraphQL\Types;

final class AuthPayloadField
{
    /**
     * False unless the sign-in path set it (only legacy phone sign-in does).
     *
     * @param  array<string, mixed>  $root
     */
    public function requiresEmail(array $root): bool
    {
        return ($root['requiresEmail'] ?? false) === true;
    }
}
