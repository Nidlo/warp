<?php

declare(strict_types=1);

namespace App\Services\Media;

use Cloudinary\Cloudinary;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class CloudinaryService
{
    private const MAX_FILE_SIZE = 10 * 1024 * 1024; // 10MB

    private const ALLOWED_MIMES = [
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    private Cloudinary $cloudinary;

    public function __construct()
    {
        $this->cloudinary = app(Cloudinary::class);
    }

    /**
     * Upload an image file to Cloudinary.
     *
     * @return array{url: string, thumbnail_url: string, public_id: string, tags: string[]}
     *
     * @throws ValidationException
     */
    public function upload(UploadedFile $file, string $folder, array $options = []): array
    {
        $this->validate($file);

        $result = $this->cloudinary->uploadApi()->upload(
            $file->getRealPath(),
            array_merge([
                'folder' => "stitchhub/{$folder}",
                'quality' => 'auto',
                'fetch_format' => 'auto',
                'eager' => [
                    ['width' => 300, 'crop' => 'fill'],
                ],
                'categorization' => 'google_tagging',
                'auto_tagging' => 0.6,
            ], $options)
        );

        $tags = [];
        if (isset($result['tags']) && is_array($result['tags'])) {
            $tags = $result['tags'];
        }

        $thumbnailUrl = $result['eager'][0]['secure_url']
            ?? $this->buildThumbnailUrl($result['secure_url']);

        return [
            'url' => $result['secure_url'],
            'thumbnail_url' => $thumbnailUrl,
            'public_id' => $result['public_id'],
            'tags' => $tags,
        ];
    }

    /**
     * Delete an image from Cloudinary by public ID.
     */
    public function delete(string $publicId): bool
    {
        $result = $this->cloudinary->uploadApi()->destroy($publicId);

        return ($result['result'] ?? '') === 'ok';
    }

    /**
     * Validate the uploaded file meets requirements.
     *
     * @throws ValidationException
     */
    private function validate(UploadedFile $file): void
    {
        if ($file->getSize() > self::MAX_FILE_SIZE) {
            throw ValidationException::withMessages([
                'file' => ['File size must not exceed 10MB.'],
            ]);
        }

        if (! in_array($file->getMimeType(), self::ALLOWED_MIMES, true)) {
            throw ValidationException::withMessages([
                'file' => ['File must be a JPEG, PNG, or WebP image.'],
            ]);
        }
    }

    /**
     * Build a thumbnail URL from the original Cloudinary URL.
     */
    private function buildThumbnailUrl(string $url): string
    {
        return str_replace('/upload/', '/upload/w_300,c_fill/', $url);
    }
}
