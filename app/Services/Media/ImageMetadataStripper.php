<?php

declare(strict_types=1);

namespace App\Services\Media;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Removes EXIF / IPTC / XMP metadata (GPS position, timestamp, camera
 * serial) from photo uploads by re-encoding them. JPEGs are re-encoded as
 * JPEG; HEIC / HEIF (the iPhone default) are converted to JPEG, which also
 * lets every browser display them. Other types are returned unchanged:
 * PNG and WebP carry no meaningful EXIF in our pipeline, and PDFs are not
 * photos.
 */
final class ImageMetadataStripper
{
    private const HEIC_MIMES = ['image/heic', 'image/heif'];

    public static function strip(UploadedFile $file): string
    {
        return self::clean($file)['bytes'];
    }

    /**
     * @return array{bytes: string, extension: string}
     *
     * @throws ValidationException when a HEIC photo cannot be converted
     */
    public static function clean(UploadedFile $file): array
    {
        $extension = $file->guessExtension() ?: $file->getClientOriginalExtension();
        $contents = file_get_contents($file->getRealPath());
        if ($contents === false) {
            return ['bytes' => '', 'extension' => $extension];
        }

        $mime = (string) $file->getMimeType();

        if (in_array($mime, self::HEIC_MIMES, true)) {
            return ['bytes' => self::heicToJpeg($contents), 'extension' => 'jpg'];
        }

        if ($mime !== 'image/jpeg') {
            return ['bytes' => $contents, 'extension' => $extension];
        }

        $image = @imagecreatefromstring($contents);
        if ($image === false) {
            // Should be unreachable after MediaValidator's mime-sniff, but
            // fail soft: storing the original beats a 500.
            return ['bytes' => $contents, 'extension' => $extension];
        }

        ob_start();
        imagejpeg($image, null, 90);
        $stripped = ob_get_clean();
        imagedestroy($image);

        return [
            'bytes' => $stripped !== false && $stripped !== '' ? $stripped : $contents,
            'extension' => 'jpg',
        ];
    }

    private static function heicToJpeg(string $contents): string
    {
        try {
            if (! class_exists(\Imagick::class)) {
                throw new \RuntimeException('Imagick is not installed.');
            }

            $image = new \Imagick;
            $image->readImageBlob($contents);
            $image->autoOrient();
            $image->stripImage();
            $image->setImageFormat('jpeg');
            $image->setImageCompressionQuality(90);
            $jpeg = $image->getImageBlob();
            $image->clear();

            return $jpeg;
        } catch (\Throwable $e) {
            report($e);

            throw ValidationException::withMessages([
                'file' => ['We could not read this HEIC photo. Please upload it as a JPEG or PNG instead.'],
            ]);
        }
    }
}
