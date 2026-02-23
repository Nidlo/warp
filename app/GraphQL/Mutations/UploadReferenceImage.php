<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Services\Media\ImageKitService;
use Illuminate\Http\UploadedFile;

final readonly class UploadReferenceImage
{
    public function __construct(
        private ImageKitService $imageKitService,
    ) {}

    /**
     * Upload a reference image for a blueprint order and return the URL.
     *
     * @param  array{file: UploadedFile}  $args
     * @return array{url: string, thumbnailUrl: string}
     */
    public function __invoke(mixed $root, array $args): array
    {
        $result = $this->imageKitService->upload($args['file'], 'references');

        return [
            'url' => $result['url'],
            'thumbnailUrl' => $result['thumbnail_url'],
        ];
    }
}
