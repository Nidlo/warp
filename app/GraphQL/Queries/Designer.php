<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Services\Profile\ProfileService;

final readonly class Designer
{
    public function __construct(
        private ProfileService $profileService,
    ) {}

    /**
     * @param  array{}  $_
     * @param  array{slug: string}  $args
     */
    public function __invoke(mixed $_, array $args): ?\App\Models\User
    {
        return $this->profileService->getDesignerBySlug($args['slug']);
    }
}
