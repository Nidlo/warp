<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Services\Media\ImageKitService;
use App\Services\Media\MediaValidator;
use Illuminate\Http\UploadedFile;

final readonly class UploadReferenceImage
{
    public function __construct(
        private ImageKitService $imageKitService,
        private MediaValidator $validator,
    ) {}

    /**
     * Upload a reference image for a blueprint order and return the URL
     * + ImageKit public_id. The public_id is what the caller persists so
     * we can later delete the asset from ImageKit when the order is
     * cancelled / blueprint cleared. Without it, every reference upload
     * leaked permanently to the CDN.
     *
     * @param  array{file: UploadedFile}  $args
     * @return array{url: string, thumbnailUrl: string, publicId: string}
     */
    public function __invoke(mixed $root, array $args): array
    {
        $this->validator->validateImage($args['file']);

        $result = $this->imageKitService->upload($args['file'], 'references');

        return [
            'url' => $result['url'],
            'thumbnailUrl' => $result['thumbnail_url'],
            'publicId' => $result['public_id'],
        ];
    }
}
