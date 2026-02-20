<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

final class HealthCheck
{
    public function __invoke(mixed $root, array $args): string
    {
        return 'StitchHub API is running';
    }
}
