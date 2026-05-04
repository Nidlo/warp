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
     * Upload a reference image for a blueprint order and return the URL.
     *
     * @param  array{file: UploadedFile}  $args
     * @return array{url: string, thumbnailUrl: string}
     */
    public function __invoke(mixed $root, array $args): array
    {
        $this->validator->validateImage($args['file']);

        $result = $this->imageKitService->upload($args['file'], 'references');

        return [
            'url' => $result['url'],
            'thumbnailUrl' => $result['thumbnail_url'],
        ];
    }
}
