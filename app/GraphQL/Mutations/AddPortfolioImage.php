<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\DesignerProfile;
use App\Services\Media\CloudinaryService;
use App\Services\Profile\PortfolioService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;

final readonly class AddPortfolioImage
{
    public function __construct(
        private PortfolioService $portfolioService,
        private CloudinaryService $cloudinaryService,
    ) {}

    /**
     * @param  array{}  $_
     * @param  array{file: UploadedFile, caption?: string}  $args
     */
    public function __invoke(mixed $_, array $args): DesignerProfile
    {
        $user = Auth::user();

        $result = $this->cloudinaryService->upload($args['file'], 'portfolio');

        return $this->portfolioService->addImage($user, [
            'url' => $result['url'],
            'thumbnail_url' => $result['thumbnail_url'],
            'public_id' => $result['public_id'],
            'tags' => $result['tags'],
            'caption' => $args['caption'] ?? null,
        ]);
    }
}
