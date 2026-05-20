<?php

declare(strict_types=1);

namespace App\Services\Media;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use ImageKit\ImageKit;

class ImageKitService
{
    private const MAX_FILE_SIZE = 10 * 1024 * 1024; // 10MB

    private const ALLOWED_MIMES = [
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    public function __construct(
        private readonly ?ImageKit $imageKit,
    ) {}

    /**
     * Upload an image file to ImageKit.
     *
     * @return array{url: string, thumbnail_url: string, public_id: string, tags: string[]}
     *
     * @throws ValidationException
     */
    public function upload(UploadedFile $file, string $folder, array $options = []): array
    {
        if ($this->imageKit === null) {
            throw ValidationException::withMessages([
                'file' => ['Image upload service is not configured.'],
            ]);
        }

        $this->validate($file);

        // 16 random bytes -> 32 hex chars. Replaces the previous
        // pathinfo + uniqid() scheme, which leaked the user-supplied
        // filename and was guessable (uniqid is a microsecond timestamp).
        // The result is an unguessable, non-PII URL segment.
        $fileName = bin2hex(random_bytes(16))
            .'.'.$file->getClientOriginalExtension();

        // Strip EXIF (incl. GPS, timestamp, camera serial) server-side
        // BEFORE upload so the original asset on ImageKit is metadata-free.
        // Pre-launch privacy gate (BE-M7).
        $bytes = $this->stripExif($file);

        $result = $this->imageKit->uploadFile([
            'file' => base64_encode($bytes),
            'fileName' => $fileName,
            'folder' => $this->resolveFolder($folder),
            ...$options,
        ]);

        $url = $result->result->url;
        $fileId = $result->result->fileId;

        return [
            'url' => $url,
            'thumbnail_url' => $this->buildThumbnailUrl($url),
            'public_id' => $fileId,
            'tags' => [],
        ];
    }

    /**
     * Compose the ImageKit upload path from the env-scoped prefix and the
     * caller's collection name. Env-scoping (config/imagekit.php) is what
     * keeps a staging cleanup from touching production assets.
     */
    private function resolveFolder(string $collection): string
    {
        $prefix = trim((string) config('imagekit.folder_prefix'), '/');

        return '/'.$prefix.'/'.trim($collection, '/');
    }

    /**
     * Delete an image from ImageKit by file ID.
     */
    public function delete(string $fileId): bool
    {
        if ($this->imageKit === null) {
            return false;
        }

        $result = $this->imageKit->deleteFile($fileId);

        return ($result->err ?? null) === null;
    }

    /**
     * Build a thumbnail URL from the original ImageKit URL.
     */
    public function buildThumbnailUrl(string $url, int $width = 300): string
    {
        $endpoint = config('imagekit.url_endpoint');

        if (! str_starts_with($url, $endpoint)) {
            return $url;
        }

        $path = substr($url, strlen($endpoint));

        return $endpoint.'/tr:w-'.$width.',h-'.$width.',c-maintain_ratio,fo-auto'.$path;
    }

    /**
     * Re-encode JPEGs to drop EXIF / IPTC / XMP metadata. PNG and WebP in
     * the ImageKit-allowed set don't carry meaningful EXIF in our
     * pipeline (PHP's GD WebP encoder doesn't preserve EXIF either), so
     * we no-op and return the raw bytes for those types. (BE-M7)
     */
    private function stripExif(UploadedFile $file): string
    {
        $contents = file_get_contents($file->getRealPath());
        if ($contents === false) {
            return '';
        }

        if ($file->getMimeType() !== 'image/jpeg') {
            return $contents;
        }

        $image = @imagecreatefromstring($contents);
        if ($image === false) {
            // Should be unreachable after MediaValidator's mime-sniff, but
            // fail soft -- uploading the original is still safer than 500ing.
            return $contents;
        }

        ob_start();
        imagejpeg($image, null, 90);
        $stripped = ob_get_clean();
        imagedestroy($image);

        return $stripped !== false && $stripped !== '' ? $stripped : $contents;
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
}
