<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\DesignerProfile;
use App\Services\Media\ImageKitService;
use App\Services\Media\MediaValidator;
use App\Services\Profile\PortfolioService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;

final readonly class AddPortfolioImage
{
    public function __construct(
        private PortfolioService $portfolioService,
        private ImageKitService $imageKitService,
        private MediaValidator $validator,
    ) {}

    /**
     * @param  array{}  $_
     * @param  array{file: UploadedFile, caption?: string}  $args
     */
    public function __invoke(mixed $_, array $args): DesignerProfile
    {
        $user = Auth::user();

        $this->validator->validateImage($args['file']);

        // Dedup: if the designer already has a portfolio entry whose
        // file_hash matches this upload, skip the ImageKit round-trip
        // and return the profile unchanged. The user dragged the same
        // file in again, so we hand back what they already have rather
        // than doubling up the gallery.
        $hash = hash_file('sha256', $args['file']->getRealPath());
        if ($this->portfolioService->findByHash($user, $hash) !== null) {
            return $user->designerProfile;
        }

        $result = $this->imageKitService->upload($args['file'], 'portfolio');

        return $this->portfolioService->addImage($user, [
            'url' => $result['url'],
            'thumbnail_url' => $result['thumbnail_url'],
            'public_id' => $result['public_id'],
            'tags' => $result['tags'],
            'caption' => $args['caption'] ?? null,
            'file_hash' => $hash,
        ]);
    }
}
