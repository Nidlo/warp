<?php

declare(strict_types=1);

namespace App\GraphQL\Scalars;

use MLL\GraphQLScalars\Regex;

final class PhoneNumber extends Regex
{
    public ?string $description = 'A phone number string, e.g. +233241234567.';

    public static function regex(): string
    {
        return '/^\+?[0-9\s\-()]{7,20}$/';
    }
}
