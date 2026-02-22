<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\DesignerProfile;
use App\Services\Profile\PortfolioService;
use Illuminate\Support\Facades\Auth;

final readonly class ReorderPortfolioImages
{
    public function __construct(
        private PortfolioService $portfolioService,
    ) {}

    /**
     * @param  array{}  $_
     * @param  array{order: int[]}  $args
     */
    public function __invoke(mixed $_, array $args): DesignerProfile
    {
        $user = Auth::user();

        return $this->portfolioService->reorderImages($user, $args['order']);
    }
}
