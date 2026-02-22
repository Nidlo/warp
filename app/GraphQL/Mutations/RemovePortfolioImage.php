<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\DesignerProfile;
use App\Services\Media\CloudinaryService;
use App\Services\Profile\PortfolioService;
use Illuminate\Support\Facades\Auth;

final readonly class RemovePortfolioImage
{
    public function __construct(
        private PortfolioService $portfolioService,
        private CloudinaryService $cloudinaryService,
    ) {}

    /**
     * @param  array{}  $_
     * @param  array{index: int}  $args
     */
    public function __invoke(mixed $_, array $args): DesignerProfile
    {
        $user = Auth::user();
        $profile = $user->designerProfile;

        // Get the image's public_id before removing so we can clean up Cloudinary
        $images = $profile?->portfolio_images ?? [];
        $index = $args['index'];

        if (isset($images[$index]['public_id'])) {
            $this->cloudinaryService->delete($images[$index]['public_id']);
        }

        return $this->portfolioService->removeImage($user, $index);
    }
}
